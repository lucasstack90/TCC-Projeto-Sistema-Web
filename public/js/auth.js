/* PAWSAFE — sessão e permissões na interface.

   O servidor é quem decide o que cada perfil pode fazer (app/Core/Permissoes.php).
   Nada da sessão fica guardado no navegador: só o cookie de sessão do PHP.
   Em cada página interna, este arquivo pergunta ao servidor quem está logado
   (GET /api/auth/eu) e, com a resposta:
     - bloqueia a página para quem não está logado ou não tem acesso;
     - aplica o tema (claro/escuro) escolhido pelo usuário, guardado no MySQL;
     - marca o <html> com classes "perfil-x", "pagina-x" e "sem-<permissão>",
       usadas pelo CSS para esconder botões (ex.: html.sem-animais-cadastrar);
     - esconde elementos com data-requer="permissão" quando ela falta, e mostra
       avisos com data-sem="permissão" justamente quando ela falta.

   Atenção: esconder na tela é só conforto. A proteção de verdade está no
   servidor, que recusa (403) qualquer ação fora do perfil.

   PawAuth.pronto         Promise: resolve quando o servidor confirmou a sessão
   PawAuth.usuario()      { id, nome, email, perfil, perfilRotulo } ou null
   PawAuth.pode('x')      true/false
   PawAuth.salvar(dados)  chamado pelo login com a resposta do servidor
   PawAuth.sair()         encerra a sessão no servidor e volta ao login
   Carregar depois de js/api.js e antes de js/sidebar.js. */

const PawAuth = (() => {
  // Páginas internas: id -> arquivo (o dashboard é o index.html da raiz de public/).
  const PAGINAS = ['dashboard', 'animais', 'adocoes', 'resgates', 'voluntarios', 'doacoes', 'estoque', 'relatorios', 'cadastros'];

  const emPages = /\/Pages\//i.test(window.location.pathname);
  const arquivo = (window.location.pathname.split('/').pop() || 'index.html').toLowerCase().replace('.html', '');
  const paginaAtual = arquivo === 'index' || arquivo === '' ? 'dashboard' : arquivo;
  const ehInterna = PAGINAS.includes(paginaAtual);

  const hrefPagina = (id) => (id === 'dashboard' ? (emPages ? '../index.html' : 'index.html') : `${emPages ? '' : 'Pages/'}${id}.html`);
  const hrefLogin = () => `${emPages ? '' : 'Pages/'}Pg_Login.html`;

  let dados = null; // só em memória, enquanto a página estiver aberta

  const usuario = () => dados?.usuario || null;
  const tema = () => dados?.tema || null;
  const pode = (permissao) => Boolean(dados?.permissoes?.includes(permissao));
  const podePagina = (id) => pode(`pagina.${id}`);
  // Primeira página que o perfil pode abrir (destino depois do login ou de um bloqueio).
  const paginaInicial = () => hrefPagina(PAGINAS.find(podePagina) || 'dashboard');

  function salvar(resposta) {
    // "todas" vem do servidor (app/Core/Permissoes.php): é a lista usada para marcar o que falta.
    dados = {
      usuario: resposta.usuario, tema: resposta.tema || null,
      permissoes: resposta.permissoes || [], todas: resposta.todas || []
    };
    if (resposta.csrf && typeof Api !== 'undefined') Api.definirCsrf(resposta.csrf);
    aplicar();
  }

  function limpar() { dados = null; }
  // O botão de tema (js/tema.js) avisa a escolha nova, já gravada no servidor.
  function definirTema(valor) { if (dados) dados.tema = valor; }

  // Classes no <html> para o CSS e data-requer para o HTML estático.
  function aplicar() {
    const raiz = document.documentElement;
    [...raiz.classList].filter(c => /^(perfil|sem)-/.test(c)).forEach(c => raiz.classList.remove(c));
    raiz.classList.add(`pagina-${paginaAtual}`);
    if (!dados) return;
    raiz.classList.add(`perfil-${dados.usuario.perfil}`);
    (dados.todas || []).filter(p => !pode(p)).forEach(p => raiz.classList.add(`sem-${p.replace('.', '-')}`));
    document.querySelectorAll('[data-requer]').forEach(el => { el.hidden = !pode(el.dataset.requer); });
    // data-sem="x": aparece só quando o perfil NÃO tem x (avisos do modo de cada perfil).
    document.querySelectorAll('[data-sem]').forEach(el => { el.hidden = pode(el.dataset.sem); });
    // Tema escolhido pelo usuário (sem escolha, segue o sistema operacional).
    if (dados.tema && typeof PawTema !== 'undefined') PawTema.aplicar(dados.tema === 'escuro', false);
  }

  async function sair() {
    try { if (typeof Api !== 'undefined') await Api.post('/auth/logout'); } catch (_) { /* sai mesmo assim */ }
    limpar();
    window.location.href = hrefLogin();
  }

  // Erro ao abrir a página (servidor desligado etc.): mostra o aviso no lugar da tela.
  function mostrarFalha(mensagem) {
    const mostrar = () => {
      document.documentElement.classList.remove('pawsafe-carregando');
      if (document.getElementById('pawsafeFalha')) return;
      document.body.insertAdjacentHTML('afterbegin', `
        <div id="pawsafeFalha" class="pawsafe-falha" role="alert">
          <i class="bi bi-wifi-off" aria-hidden="true"></i>
          <div><strong>Não foi possível abrir esta tela.</strong><p></p>
          <button type="button" class="btn btn-green btn-sm">Tentar de novo</button></div>
        </div>`);
      document.querySelector('#pawsafeFalha p').textContent = mensagem;
      document.querySelector('#pawsafeFalha button').addEventListener('click', () => window.location.reload());
    };
    if (document.body) mostrar(); else document.addEventListener('DOMContentLoaded', mostrar);
  }

  const mensagemDeErro = (erro) => (erro?.status === undefined
    ? 'Sem conexão com o servidor. Verifique se o Apache e o MySQL do XAMPP estão ligados.'
    : erro.message);

  // ---------- Guarda das páginas internas ----------
  // "pronto" só resolve com a sessão confirmada; se a pessoa não puder ficar na
  // página, ela é redirecionada e a promessa nunca resolve (a tela não é montada).
  const pronto = !ehInterna
    ? Promise.resolve(null)
    : Api.get('/auth/eu').then((resposta) => {
      salvar(resposta);
      if (!podePagina(paginaAtual)) {
        window.location.replace(paginaInicial());
        return new Promise(() => {});
      }
      document.addEventListener('DOMContentLoaded', aplicar);
      document.dispatchEvent(new CustomEvent('pawsafe:sessao', { detail: usuario() }));
      return usuario();
    }, (erro) => {
      if (erro.status === 401) {
        window.location.replace(hrefLogin());
      } else {
        mostrarFalha(mensagemDeErro(erro));
      }
      return new Promise(() => {});
    });

  return {
    pronto, usuario, tema, definirTema, pode, podePagina, salvar, limpar, sair, paginaInicial, hrefPagina, aplicar,
    mostrarFalha, mensagemDeErro, PAGINAS
  };
})();
