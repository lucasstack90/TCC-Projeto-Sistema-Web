/* PAWSAFE — "Criar senha nova" (aberta pelo link do e-mail).
   O código vem depois do "#" do endereço (#token=...): essa parte não é enviada
   ao servidor ao abrir a página nem fica em logs. Logo ao abrir, o código sai
   da barra de endereço e do histórico; a página confere se o link ainda vale
   (POST /api/auth/redefinir/validar) e grava a senha nova (POST /api/auth/redefinir). */
(() => {
  const $ = (id) => document.getElementById(id);
  const token = new URLSearchParams(window.location.hash.slice(1)).get('token') || '';
  if (window.location.hash) history.replaceState(null, '', window.location.pathname);

  const invalido = (texto) => {
    $('pageTitle').textContent = 'Link inválido';
    $('resetIntro').textContent = texto;
    $('resetForm').classList.add('d-none');
    $('resetAgain').hidden = false;
  };

  const show = (texto) => {
    $('resetMessage').className = 'alert login-alert alert-warning';
    $('resetMessage').textContent = texto;
  };

  document.querySelectorAll('[data-toggle-password]').forEach(btn => btn.addEventListener('click', () => {
    const campos = [$('newPassword'), $('confirmPassword')];
    const mostrar = campos[0].type === 'password';
    campos.forEach(c => { c.type = mostrar ? 'text' : 'password'; });
    btn.innerHTML = `<i class="bi bi-eye${mostrar ? '-slash' : ''}"></i>`;
    btn.setAttribute('aria-label', mostrar ? 'Ocultar senha' : 'Mostrar senha');
    btn.setAttribute('aria-pressed', String(mostrar));
  }));

  ['newPassword', 'confirmPassword'].forEach(id => $(id).addEventListener('input', () => $('resetMessage').classList.add('d-none')));

  (async () => {
    if (!token) {
      invalido('Abra esta página pelo link enviado ao seu e-mail.');
      return;
    }
    try {
      const r = await Api.post('/auth/redefinir/validar', { token });
      $('resetIntro').textContent = `${r.nome}, escolha a senha que você vai usar a partir de agora.`;
      $('resetForm').classList.remove('d-none');
      $('newPassword').focus();
    } catch (err) {
      invalido(err.status === undefined ? 'Não foi possível falar com o servidor. Tente de novo em instantes.' : err.message);
    }
  })();

  $('resetForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    const senha = $('newPassword').value;
    if (senha.length < 8) return show('A senha precisa ter pelo menos 8 caracteres.');
    if (senha !== $('confirmPassword').value) return show('As duas senhas não são iguais.');

    $('resetSubmit').disabled = true;
    try {
      const r = await Api.post('/auth/redefinir', { token, senha });
      $('resetForm').classList.add('d-none');
      $('resetIntro').textContent = 'Pronto!';
      $('resetDoneText').textContent = `${r.mensagem} Enviamos um aviso para o seu e-mail.`;
      $('resetDone').classList.remove('d-none');
    } catch (err) {
      $('resetSubmit').disabled = false;
      if (err.status === 410) invalido(err.message);
      else show(err.status === undefined ? 'Não foi possível falar com o servidor.' : err.message);
    }
  });
})();
