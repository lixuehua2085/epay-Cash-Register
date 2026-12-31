<?php
declare(strict_types=1);
namespace Cashier;

final class DailyStatements
{
    public const MAX_BYTES = 5242880;
    private const MAX_ROWS = 20000;
    public const KINDS = [
        'duplicate_order' => '上游订单号重复', 'duplicate_trade' => '上游交易号重复',
        'local_missing' => '本地无订单', 'local_unpaid' => '本地尚未确认',
        'date_mismatch' => '本地确认日期不同', 'provider_mismatch' => '上游商户不同',
        'amount_mismatch' => '金额不一致', 'trade_mismatch' => '交易号不一致',
        'upstream_missing' => '上游账单缺少订单',
    ];
    private array $pids = [];

    public function __construct(private Config $config, private Database $db) {}

    public static function pid(string $pid): string
    {
        if (!preg_match('/^[0-9]{1,32}$/D', $pid)) {
            throw new \InvalidArgumentException('Invalid provider ID');
        }
        return $pid;
    }

    private function provider(int $revision): ?string
    {
        if (!array_key_exists($revision, $this->pids)) {
            $config = $this->config->adminKeyFile === '' ? $this->config :
                $this->config->providerAtRevision($revision, $this->db);
            $this->pids[$revision] = ($config->provider['driver'] ?? '') === 'epay'
                ? (string)$config->provider['pid'] : null;
        }
        return $this->pids[$revision];
    }

    private function lockScope(string $date, string $pid): array
    {
        $sql = $this->db->driver === 'sqlite' ?
            'INSERT OR IGNORE INTO statement_scopes (bill_date, provider_pid) VALUES (?, ?)' :
            'INSERT IGNORE INTO statement_scopes (bill_date, provider_pid) VALUES (?, ?)';
        $this->db->pdo->prepare($sql)->execute([$date, $pid]);
        $stmt = $this->db->pdo->prepare(
            'SELECT * FROM statement_scopes WHERE bill_date = ? AND provider_pid = ?' . $this->db->lockSuffix()
        );
        $stmt->execute([$date, $pid]);
        return $stmt->fetch();
    }

    // The input is a paid-transaction export in the documented three-column format.
    private function parse($stream): array
    {
        if (!is_resource($stream)) { throw new \InvalidArgumentException('Invalid statement file'); }
        $hash = hash_init('sha256');
        $bytes = 0;
        $line = 0;
        $rows = [];
        $total = 0;
        while (($raw = fgets($stream, 4098)) !== false) {
            $bytes += strlen($raw);
            if ($bytes > self::MAX_BYTES || strlen($raw) > 4096) {
                throw new \InvalidArgumentException('Statement file is too large');
            }
            hash_update($hash, $raw);
            $line++;
            if ($line === 1) { $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw); }
            if ($line > 1 && trim($raw) === '') { continue; }
            $fields = array_map('trim', str_getcsv(rtrim($raw, "\r\n"), ',', '"', ''));
            if ($line === 1) {
                if ($fields !== ['out_trade_no', 'trade_no', 'money']) {
                    throw new \InvalidArgumentException('Invalid statement header');
                }
                continue;
            }
            if (count($fields) !== 3 || !preg_match('/^[a-f0-9]{32}$/D', $fields[0]) ||
                !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $fields[1]) || count($rows) >= self::MAX_ROWS) {
                throw new \InvalidArgumentException('Invalid statement row ' . $line);
            }
            try { $amount = Money::parse($fields[2]); }
            catch (HttpError) { throw new \InvalidArgumentException('Invalid statement amount at row ' . $line); }
            $rows[] = ['order_id' => $fields[0], 'trade_no' => $fields[1], 'amount' => $amount];
            $total += $amount;
        }
        if ($line === 0 || !feof($stream)) { throw new \InvalidArgumentException('Statement file is incomplete'); }
        return [$rows, $total, hash_final($hash)];
    }

    public function import(string $date, string $pid, $stream, ?int $actor = null): int
    {
        ReportDate::completed($date);
        self::pid($pid);
        [$rows, $total, $hash] = $this->parse($stream);
        $this->db->transaction(function () use ($date, $pid, $rows, $total, $hash, $actor) {
            $scope = $this->lockScope($date, $pid);
            if ($scope['active_batch_id'] !== null) {
                $stmt = $this->db->pdo->prepare('SELECT file_hash FROM statement_batches WHERE id = ?');
                $stmt->execute([$scope['active_batch_id']]);
                if ($stmt->fetchColumn() === $hash) { return; }
            }
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO statement_batches (bill_date, provider_pid, file_hash, row_count, amount_minor, imported_at, actor_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$date, $pid, $hash, count($rows), $total, time(), $actor]);
            $batch = (int)$this->db->pdo->lastInsertId();
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO statement_lines (batch_id, line_no, order_id, trade_no, amount_minor) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($rows as $i => $row) {
                $stmt->execute([$batch, $i + 1, $row['order_id'], $row['trade_no'], $row['amount']]);
            }
            $stmt = $this->db->pdo->prepare('UPDATE statement_scopes SET active_batch_id = ? WHERE bill_date = ? AND provider_pid = ?');
            $stmt->execute([$batch, $date, $pid]);
            if ($actor !== null) { AdminAudit::record($this->db, $actor, 'statement_import', $date . ' ' . $pid); }
        });
        return $this->reconcile($date, $pid);
    }

    private function ordersInDay(int $start, int $end): array
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT o.id, o.provider_trade_no, o.amount_minor, o.status, o.paid_at, COALESCE(s.revision, 0) AS revision
             FROM orders o LEFT JOIN order_settings s ON s.order_id = o.id
             WHERE o.status = 'paid' AND o.paid_at >= ? AND o.paid_at < ? ORDER BY o.id LIMIT 20001"
        );
        $stmt->execute([$start, $end]);
        $rows = $stmt->fetchAll();
        if (count($rows) > self::MAX_ROWS) { throw new \RuntimeException('Daily order limit exceeded'); }
        return $rows;
    }

    private function lookup(array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $sql = "SELECT o.id, o.provider_trade_no, o.amount_minor, o.status, o.paid_at, COALESCE(s.revision, 0) AS revision
                    FROM orders o LEFT JOIN order_settings s ON s.order_id = o.id WHERE o.id IN (" .
                implode(',', array_fill(0, count($chunk), '?')) . ')';
            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $row) { $found[$row['id']] = $row; }
        }
        return $found;
    }

    public function reconcile(string $date, string $pid): int
    {
        ReportDate::completed($date);
        self::pid($pid);
        [$start, $end] = ReportDate::bounds($date);
        return $this->db->transaction(function () use ($date, $pid, $start, $end) {
            $scope = $this->lockScope($date, $pid);
            $local = [];
            $localAmount = 0;
            foreach ($this->ordersInDay($start, $end) as $row) {
                if ($this->provider((int)$row['revision']) !== $pid) { continue; }
                $local[$row['id']] = $row;
                $localAmount += (int)$row['amount_minor'];
            }
            $lines = [];
            if ($scope['active_batch_id'] !== null) {
                $stmt = $this->db->pdo->prepare('SELECT * FROM statement_lines WHERE batch_id = ? ORDER BY line_no');
                $stmt->execute([$scope['active_batch_id']]);
                $lines = $stmt->fetchAll();
            }
            $issues = [];
            $add = static function (string $kind, ?string $order, ?string $trade, ?int $localAmount, ?int $upstreamAmount)
                use (&$issues): void {
                $key = hash('sha256', json_encode([$kind, $order, $trade, $localAmount, $upstreamAmount], JSON_THROW_ON_ERROR));
                $issues[$key] = compact('kind', 'order', 'trade', 'localAmount', 'upstreamAmount');
            };
            $matched = 0;
            $upstreamAmount = 0;
            if ($scope['active_batch_id'] !== null) {
                $orderCounts = array_count_values(array_column($lines, 'order_id'));
                $tradeCounts = array_count_values(array_column($lines, 'trade_no'));
                $missing = array_values(array_diff(array_keys($orderCounts), array_keys($local)));
                $other = $this->lookup($missing);
                foreach ($lines as $line) {
                    $id = $line['order_id'];
                    $trade = $line['trade_no'];
                    $amount = (int)$line['amount_minor'];
                    $upstreamAmount += $amount;
                    $row = $local[$id] ?? $other[$id] ?? null;
                    $localValue = $row ? (int)$row['amount_minor'] : null;
                    $duplicate = false;
                    if ($orderCounts[$id] > 1) { $add('duplicate_order', $id, null, $localValue, null); $duplicate = true; }
                    if ($tradeCounts[$trade] > 1) { $add('duplicate_trade', null, $trade, null, null); $duplicate = true; }
                    if ($duplicate) { continue; }
                    if (!$row) { $add('local_missing', $id, $trade, null, $amount); continue; }
                    if ($this->provider((int)$row['revision']) !== $pid) {
                        $add('provider_mismatch', $id, $trade, $localValue, $amount); continue;
                    }
                    if ($row['status'] !== 'paid') { $add('local_unpaid', $id, $trade, $localValue, $amount); continue; }
                    if (!isset($local[$id])) { $add('date_mismatch', $id, $trade, $localValue, $amount); continue; }
                    $same = true;
                    if ($localValue !== $amount) { $add('amount_mismatch', $id, $trade, $localValue, $amount); $same = false; }
                    if ($row['provider_trade_no'] !== $trade) {
                        $add('trade_mismatch', $id, $trade, $localValue, $amount); $same = false;
                    }
                    if ($same) { $matched++; }
                }
                foreach ($local as $id => $row) {
                    if (!isset($orderCounts[$id])) { $add('upstream_missing', $id, $row['provider_trade_no'], (int)$row['amount_minor'], null); }
                }
            }
            ksort($issues);
            $status = $scope['active_batch_id'] === null ? 'awaiting_bill' : ($issues ? 'differences' : 'matched');
            $summary = [$scope['active_batch_id'], $status, count($local), $localAmount, count($lines), $upstreamAmount, $matched, $issues];
            $fingerprint = hash('sha256', json_encode($summary, JSON_THROW_ON_ERROR));
            $reviews = [];
            if ($scope['latest_report_id'] !== null) {
                $stmt = $this->db->pdo->prepare('SELECT fingerprint FROM statement_reports WHERE id = ?');
                $stmt->execute([$scope['latest_report_id']]);
                if ($stmt->fetchColumn() === $fingerprint) { return (int)$scope['latest_report_id']; }
                $stmt = $this->db->pdo->prepare('SELECT * FROM statement_issues WHERE report_id = ?');
                $stmt->execute([$scope['latest_report_id']]);
                foreach ($stmt->fetchAll() as $review) { $reviews[$review['issue_key']] = $review; }
            }
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO statement_reports (bill_date, provider_pid, batch_id, fingerprint, status, local_count,
                 local_amount, upstream_count, upstream_amount, matched_count, issue_count, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$date, $pid, $scope['active_batch_id'], $fingerprint, $status, count($local), $localAmount,
                count($lines), $upstreamAmount, $matched, count($issues), time()]);
            $report = (int)$this->db->pdo->lastInsertId();
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO statement_issues (report_id, issue_key, kind, order_id, trade_no, local_amount, upstream_amount,
                 review_status, review_note, reviewed_by, reviewed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($issues as $key => $issue) {
                $review = $reviews[$key] ?? [];
                $stmt->execute([$report, $key, $issue['kind'], $issue['order'], $issue['trade'],
                    $issue['localAmount'], $issue['upstreamAmount'], $review['review_status'] ?? 'open',
                    $review['review_note'] ?? null, $review['reviewed_by'] ?? null, $review['reviewed_at'] ?? null]);
            }
            $this->db->pdo->prepare('UPDATE statement_scopes SET latest_report_id = ? WHERE bill_date = ? AND provider_pid = ?')
                ->execute([$report, $date, $pid]);
            return $report;
        });
    }

    public function runRecent(int $days = 7): array
    {
        if ($days < 1 || $days > 31) { throw new \InvalidArgumentException('Invalid day count'); }
        $counts = ['reports' => 0, 'errors' => 0];
        for ($i = 1; $i <= $days; $i++) {
            $day = ReportDate::today()->modify('-' . $i . ' days');
            $date = $day->format('Y-m-d');
            [$start, $end] = ReportDate::bounds($date);
            $pids = [];
            $current = $this->provider($this->config->settingsRevision);
            if ($current !== null) { $pids[$current] = true; }
            $stmt = $this->db->pdo->prepare('SELECT provider_pid FROM statement_scopes WHERE bill_date = ?');
            $stmt->execute([$date]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $pid) { $pids[$pid] = true; }
            $stmt = $this->db->pdo->prepare(
                "SELECT DISTINCT COALESCE(s.revision, 0) AS revision FROM orders o
                 LEFT JOIN order_settings s ON s.order_id = o.id
                 WHERE o.status = 'paid' AND o.paid_at >= ? AND o.paid_at < ?"
            );
            $stmt->execute([$start, $end]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $revision) {
                $pid = $this->provider((int)$revision);
                if ($pid !== null) { $pids[$pid] = true; }
            }
            foreach (array_keys($pids) as $pid) {
                try { $this->reconcile($date, (string)$pid); $counts['reports']++; }
                catch (\Throwable) {
                    $counts['errors']++;
                    error_log('cashier statement reconciliation failed date=' . $date);
                }
            }
        }
        return $counts;
    }

    public function review(int $issueId, int $reportId, string $status, string $note, int $actor): void
    {
        if ($issueId < 1 || !in_array($status, ['open', 'acknowledged'], true) ||
            strlen($note) > 500 || !preg_match('//u', $note) || preg_match('/[\x00-\x1f\x7f]/', $note) ||
            ($status === 'acknowledged' && trim($note) === '')) {
            throw new \InvalidArgumentException('Invalid review');
        }
        $this->db->transaction(function () use ($issueId, $reportId, $status, $note, $actor) {
            $stmt = $this->db->pdo->prepare(
                'SELECT r.bill_date, r.provider_pid, r.id AS report_id FROM statement_issues i
                 JOIN statement_reports r ON r.id = i.report_id WHERE i.id = ?'
            );
            $stmt->execute([$issueId]);
            $row = $stmt->fetch();
            if (!$row || (int)$row['report_id'] !== $reportId) { throw new HttpError(404, 'report_not_found'); }
            $scope = $this->lockScope($row['bill_date'], $row['provider_pid']);
            if ((int)$scope['latest_report_id'] !== (int)$row['report_id']) { throw new HttpError(409, 'settings_changed'); }
            $stmt = $this->db->pdo->prepare(
                'UPDATE statement_issues SET review_status = ?, review_note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?'
            );
            $stmt->execute([$status, $note, $actor, time(), $issueId]);
            AdminAudit::record($this->db, $actor, 'statement_review', (string)$issueId);
        });
    }

    public function listing(): array
    {
        return $this->db->pdo->query(
            'SELECT s.bill_date, s.provider_pid, s.active_batch_id, r.id AS report_id, r.status, r.local_count,
             r.local_amount, r.upstream_count, r.upstream_amount, r.matched_count, r.issue_count, r.created_at
             FROM statement_scopes s
             LEFT JOIN statement_reports r ON r.id = s.latest_report_id
             ORDER BY s.bill_date DESC, s.provider_pid LIMIT 100'
        )->fetchAll();
    }

    public function detail(int $id, int $page): array
    {
        if ($id < 1 || $page < 1 || $page > 10000) { throw new \InvalidArgumentException('Invalid report'); }
        $stmt = $this->db->pdo->prepare('SELECT * FROM statement_reports WHERE id = ?');
        $stmt->execute([$id]);
        $report = $stmt->fetch();
        if (!$report) { throw new HttpError(404, 'report_not_found'); }
        $stmt = $this->db->pdo->prepare('SELECT latest_report_id FROM statement_scopes WHERE bill_date = ? AND provider_pid = ?');
        $stmt->execute([$report['bill_date'], $report['provider_pid']]);
        $latest = (int)$stmt->fetchColumn() === $id;
        $stmt = $this->db->pdo->prepare('SELECT * FROM statement_issues WHERE report_id = ? ORDER BY id LIMIT 50 OFFSET ' . (($page - 1) * 50));
        $stmt->execute([$id]);
        $issues = $stmt->fetchAll();
        $stmt = $this->db->pdo->prepare(
            'SELECT id, created_at, status FROM statement_reports WHERE bill_date = ? AND provider_pid = ? ORDER BY id DESC LIMIT 20'
        );
        $stmt->execute([$report['bill_date'], $report['provider_pid']]);
        return ['report' => $report, 'issues' => $issues, 'page' => $page, 'latest' => $latest, 'history' => $stmt->fetchAll()];
    }
}
