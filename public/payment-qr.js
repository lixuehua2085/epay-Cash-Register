(() => {
  'use strict';
  for (const container of document.querySelectorAll('[data-payment-qr]')) {
    const canvas = container.querySelector('canvas');
    const message = container.querySelector('[data-qr-error]');
    try {
      const code = qrcode(0, 'M');
      code.addData(container.dataset.paymentQr, 'Byte');
      code.make();
      const count = code.getModuleCount();
      const margin = 4;
      const scale = Math.max(2, Math.floor(360 / (count + margin * 2)));
      canvas.width = canvas.height = (count + margin * 2) * scale;
      const context = canvas.getContext('2d');
      context.fillStyle = '#fff';
      context.fillRect(0, 0, canvas.width, canvas.height);
      context.fillStyle = '#000';
      for (let row = 0; row < count; row++) {
        for (let col = 0; col < count; col++) {
          if (code.isDark(row, col)) {
            context.fillRect((col + margin) * scale, (row + margin) * scale, scale, scale);
          }
        }
      }
      canvas.hidden = false;
      message.hidden = true;
    } catch (_) {
      message.textContent = '二维码无法显示，请刷新页面或联系业务方。';
    }
  }
})();
