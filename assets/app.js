// ExpiryGuard: confirm destructive actions, auto-apply filters, fade out success messages.
document.addEventListener('submit', (e) => {
  const message = e.target.dataset.confirm;
  if (message && !confirm(message)) e.preventDefault();
});
document.querySelectorAll('select[data-autosubmit]').forEach((select) =>
  select.addEventListener('change', () => select.form.submit()));
setTimeout(() => document.querySelectorAll('.alert-success').forEach((alert) =>
  bootstrap.Alert.getOrCreateInstance(alert).close()), 4000);
