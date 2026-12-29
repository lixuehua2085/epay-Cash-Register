(() => {
  const reset = () => {
    document.querySelectorAll('form.action-form[aria-busy="true"]').forEach((form) => {
      const button = form.querySelector('button[type="submit"]');
      if (button && button.dataset.originalLabel) {
        button.textContent = button.dataset.originalLabel;
        delete button.dataset.originalLabel;
        button.disabled = false;
      }
      form.removeAttribute('aria-busy');
    });
  };

  document.querySelectorAll('form.action-form').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (event.defaultPrevented) return;
      const button = form.querySelector('button[type="submit"]');
      if (!button || button.disabled) return;
      button.dataset.originalLabel = button.textContent;
      button.textContent = '处理中…';
      button.disabled = true;
      form.setAttribute('aria-busy', 'true');
    });
  });
  window.addEventListener('pageshow', reset);
})();
