/* PAWSAFE — registro dos pedidos dos titulares (LGPD), só para a coordenação.
   Mostra quem exportou ou anonimizou dados de qual cadastro, e quando. Os pedidos
   são atendidos nas fichas de Adoções (adotante) e Voluntários; aqui fica o histórico.
   Dados pela API GET /api/lgpd/solicitacoes. Depende de: Bootstrap 5, js/utils.js, js/api.js.

   PawLgpd.open()   abre o registro */

const PawLgpd = (() => {
  const { escapeHtml } = PawUtils;
  const el = (id) => document.getElementById(id);
  const ACAO = { exportacao: 'Exportação dos dados', anonimizacao: 'Anonimização' };
  const TITULAR = { adotante: 'Adotante', voluntario: 'Voluntário(a)' };
  let modal = null;

  const dataHora = (texto) => {
    const [data, hora = ''] = String(texto).split(' ');
    return `${PawUtils.formatDate(data)} ${hora.slice(0, 5)}`;
  };

  function build() {
    if (modal) return;
    document.body.insertAdjacentHTML('beforeend', `
<div class="modal fade" id="lgpdModal" tabindex="-1" aria-labelledby="lgpdModalTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><div><h2 id="lgpdModalTitle">Pedidos dos titulares (LGPD)</h2><p>Exportações e anonimizações feitas no sistema. Para atender um pedido, abra a ficha do adotante (Adoções) ou do voluntário.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
  <div class="modal-body">
    <div id="lgpdList"></div>
    <p class="text-secondary small mt-3 mb-0">O contato do encarregado de dados, mostrado na <a href="privacidade.html" target="_blank" rel="noopener">política de privacidade</a>, é configurado em Relatórios → Configurar relatório.</p>
  </div>
</div></div></div>`);
    modal = new bootstrap.Modal(el('lgpdModal'));
  }

  function render(lista) {
    el('lgpdList').innerHTML = !lista.length
      ? '<p class="text-secondary mb-0">Nenhum pedido atendido até agora.</p>'
      : `<div class="table-responsive"><table class="table align-middle mb-0">
          <thead><tr><th scope="col">Quando</th><th scope="col">Pedido</th><th scope="col">Cadastro</th><th scope="col">Atendido por</th><th scope="col">Observação</th></tr></thead>
          <tbody>${lista.map(s => `<tr>
            <td class="text-nowrap">${escapeHtml(dataHora(s.at))}</td>
            <td>${escapeHtml(ACAO[s.action] ?? s.action)}</td>
            <td class="text-nowrap">${escapeHtml(TITULAR[s.holderType] ?? s.holderType)} nº ${s.holderId}</td>
            <td>${escapeHtml(s.user || '—')}</td>
            <td>${escapeHtml(s.note || '—')}</td>
          </tr>`).join('')}</tbody></table></div>`;
  }

  async function open() {
    build();
    el('lgpdList').innerHTML = '<p class="text-secondary mb-0">Carregando...</p>';
    modal.show();
    try {
      render(await Api.get('/lgpd/solicitacoes'));
    } catch (erro) {
      el('lgpdList').innerHTML = `<p class="text-danger mb-0">${escapeHtml(PawUtils.erroApi(erro))}</p>`;
    }
  }

  return { open };
})();
