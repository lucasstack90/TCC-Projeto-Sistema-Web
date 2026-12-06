/* PAWSAFE — política de privacidade (página pública).
   Completa o texto com o nome da ONG e o contato do encarregado de dados,
   cadastrados em Relatórios → Configurar (GET /api/privacidade, sem login).
   Sem resposta do servidor, a página continua legível com o texto genérico.
   Depende de: js/api.js. */

(async () => {
  const $ = (id) => document.getElementById(id);

  // Link "mailto:" montado pelo DOM (o texto vem do banco: nada de innerHTML).
  const linkEmail = (email) => {
    const a = document.createElement('a');
    a.href = `mailto:${email}`;
    a.textContent = email;
    return a;
  };

  let c;
  try {
    c = await Api.get('/privacidade');
  } catch (e) {
    return;
  }

  if (c.org) document.querySelectorAll('[data-org]').forEach(el => { el.textContent = c.org; });
  if (c.cnpj) $('pCnpj').textContent = ` (CNPJ ${c.cnpj})`;
  if (c.dpoName) $('pDpoName').textContent = c.dpoName;

  const email = c.dpoEmail || c.email;
  if (email) {
    $('pDpoEmail').replaceChildren(linkEmail(email));
    $('pDpoEmail2').replaceChildren(linkEmail(email));
  }

  const outros = [c.phone, c.dpoEmail && c.email !== c.dpoEmail ? c.email : '', c.city].filter(Boolean);
  if (outros.length) {
    $('pOrgContact').textContent = outros.join(' · ');
    $('pOrgContactRow').hidden = false;
  }
})();
