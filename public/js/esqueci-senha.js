/* PAWSAFE — "Esqueci minha senha".
   Pede ao servidor um link de redefinição para o e-mail informado
   (POST /api/auth/esqueci). A resposta é sempre a mesma, exista a conta ou não:
   assim ninguém descobre por aqui quais e-mails têm cadastro. */
(() => {
  const form = document.getElementById('forgotForm');
  const email = document.getElementById('email');
  const message = document.getElementById('forgotMessage');
  const submit = document.getElementById('forgotSubmit');

  const show = (tipo, texto) => {
    message.className = `alert login-alert alert-${tipo}`;
    message.textContent = texto;
  };

  email.addEventListener('input', () => {
    email.classList.remove('is-invalid');
    document.getElementById('emailError').classList.remove('d-block');
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!email.value.trim() || !email.validity.valid) {
      email.classList.add('is-invalid');
      document.getElementById('emailError').classList.add('d-block');
      return;
    }
    submit.disabled = true;
    show('info', 'Enviando...');
    try {
      const r = await Api.post('/auth/esqueci', { email: email.value.trim() });
      show('success', r.mensagem);
      // Evita reenvios seguidos sem querer; dá para pedir de novo depois de alguns segundos.
      setTimeout(() => { submit.disabled = false; }, 15000);
    } catch (err) {
      submit.disabled = false;
      show(err.status === 429 ? 'warning' : 'danger', err.status === undefined
        ? 'Não foi possível falar com o servidor. Verifique se o Apache e o MySQL do XAMPP estão ligados.'
        : err.message);
    }
  });
})();
