// ExpiryGuard: confirm destructive actions, auto-apply filters, fade out success messages, password toggle, expiry modal.
document.addEventListener('submit', (e) => {
  const message = e.target.dataset.confirm;
  if (message && !confirm(message)) e.preventDefault();
});
document.querySelectorAll('select[data-autosubmit]').forEach((select) =>
  select.addEventListener('change', () => select.form.submit()));
setTimeout(() => document.querySelectorAll('.alert-success').forEach((alert) =>
  bootstrap.Alert.getOrCreateInstance(alert).close()), 4000);

document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
  btn.addEventListener('click', () => {
    const input = document.getElementById(btn.dataset.togglePassword);
    if (!input) return;
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.textContent = show ? 'Hide' : 'Show';
  });
});

const expiryModal = document.getElementById('expiryModal');
if (expiryModal) {
  expiryModal.addEventListener('show.bs.modal', (e) => {
    const btn = e.relatedTarget;
    if (!btn) return;
    document.getElementById('expiryModalBatchId').value = btn.dataset.batchId || '';
    document.getElementById('expiryModalBatchLabel').textContent = '#' + (btn.dataset.batchId || '') + ' (' + (btn.dataset.productName || '') + ')';
    document.getElementById('expiryModalDate').value = btn.dataset.expiry || '';
  });
}
