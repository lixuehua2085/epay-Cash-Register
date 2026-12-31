<?php
declare(strict_types=1);
namespace Cashier;

final class BusinessStatistics
{
    public function __construct(private Database $db) {}

    public function report(string $from, string $to, string $app = ''): array
    {
        $first = ReportDate::day($from);
        $last = ReportDate::day($to);
        if ($first > $last || $last > ReportDate::today() || $first->diff($last)->days > 89 ||
            ($app !== '' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $app))) {
            throw new \InvalidArgumentException('Invalid statistics range');
        }
        $start = $first->getTimestamp();
        $end = $last->modify('+1 day')->getTimestamp();
        $filter = $app === '' ? '' : ' AND o.app_id = ?';
        $args = $app === '' ? [$start, $end] : [$start, $end, $app];
        $created = $this->db->pdo->prepare(
            "SELECT o.app_id, FLOOR((o.created_at + 28800) / 86400) AS day_no, COUNT(*) AS total,
             SUM(CASE WHEN o.status = 'paid' THEN 1 ELSE 0 END) AS paid
             FROM orders o WHERE o.created_at >= ? AND o.created_at < ?" . $filter .
            ' GROUP BY o.app_id, day_no'
        );
        $created->execute($args);
        $paid = $this->db->pdo->prepare(
            "SELECT o.app_id, FLOOR((o.paid_at + 28800) / 86400) AS day_no, COUNT(*) AS total,
             SUM(o.amount_minor) AS amount,
             SUM(CASE WHEN e.state = 'delivered' THEN 1 ELSE 0 END) AS delivered,
             SUM(CASE WHEN e.state = 'dead' THEN 1 ELSE 0 END) AS dead,
             SUM(CASE WHEN e.state = 'pending' THEN 1 ELSE 0 END) AS pending
             FROM orders o LEFT JOIN outbox e ON e.order_id = o.id AND e.event_type = 'order.paid'
             WHERE o.status = 'paid' AND o.paid_at >= ? AND o.paid_at < ?" . $filter .
            ' GROUP BY o.app_id, day_no'
        );
        $paid->execute($args);
        $zero = ['created' => 0, 'cohort_paid' => 0, 'payments' => 0, 'amount' => 0,
            'delivered' => 0, 'dead' => 0, 'pending' => 0];
        $days = [];
        for ($d = $first; $d <= $last; $d = $d->modify('+1 day')) { $days[$d->format('Y-m-d')] = $zero; }
        $apps = [];
        foreach ($created->fetchAll() as $row) {
            $id = $row['app_id']; $day = gmdate('Y-m-d', (int)$row['day_no'] * 86400);
            $apps[$id] ??= $zero;
            $apps[$id]['created'] += (int)$row['total']; $apps[$id]['cohort_paid'] += (int)$row['paid'];
            $days[$day]['created'] += (int)$row['total']; $days[$day]['cohort_paid'] += (int)$row['paid'];
        }
        foreach ($paid->fetchAll() as $row) {
            $id = $row['app_id']; $day = gmdate('Y-m-d', (int)$row['day_no'] * 86400);
            $apps[$id] ??= $zero;
            $values = ['payments' => (int)$row['total'], 'amount' => (int)$row['amount'],
                'delivered' => (int)$row['delivered'], 'dead' => (int)$row['dead'], 'pending' => (int)$row['pending']];
            foreach ($values as $key => $value) { $apps[$id][$key] += $value; $days[$day][$key] += $value; }
        }
        $total = $zero;
        foreach ($days as $day) { foreach ($day as $key => $value) { $total[$key] += $value; } }
        ksort($apps);
        return compact('from', 'to', 'app', 'total', 'apps', 'days');
    }
}
