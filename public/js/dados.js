/* PAWSAFE — dados das telas, vindos do servidor (PHP + MySQL).

   Tudo fica no banco: animais, adotantes, processos de adoção, resgates, estoque,
   voluntários, doações, despesas, orçamento e relatório. Nada é guardado no
   navegador (nem localStorage, nem sessionStorage).

   Como uma página usa:
     PawData.iniciar(['animals', 'rescues'], () => { ...monta a tela... });
       espera o servidor confirmar a sessão (js/auth.js), busca as listas na API
       e só então monta a tela (até lá ela fica oculta).
     PawData.loadRescues()      cópia da lista que veio do servidor
     PawData.set('rescues', l)  atualiza a cópia em memória depois de gravar na API
   As gravações são feitas pela API (js/api.js), uma ação de cada vez; o servidor
   confere as regras e as permissões de cada perfil.

   Aqui também ficam as listas fixas (status, etapas, categorias) e os cálculos
   do estoque, usados por várias telas. */

const PawData = (() => {

  const STATUS = ['Disponível', 'Adotado', 'Em Tratamento', 'Resgatado', 'Em Lar Temporário'];
  const SPECIES = ['Cão', 'Gato', 'Outros'];

  // Classe CSS de cada status (cores definidas em CSS/base.css).
  const STATUS_CLASS = {
    'Disponível': 'status-disponivel',
    'Adotado': 'status-adotado',
    'Em Tratamento': 'status-tratamento',
    'Resgatado': 'status-resgatado',
    'Em Lar Temporário': 'status-temporario'
  };
  const statusClass = (status) => STATUS_CLASS[status] || 'status-disponivel';

  // ================= Adoções =================
  // Etapas do processo, na ordem. As três primeiras são "em andamento".
  const ADOPTION_STAGES = ['Novo', 'Em análise', 'Aprovada', 'Concluída', 'Recusada', 'Cancelada'];
  const ACTIVE_STAGES = ['Novo', 'Em análise', 'Aprovada'];

  const STAGE_CLASS = {
    'Novo': 'stage-novo',
    'Em análise': 'stage-analise',
    'Aprovada': 'stage-aprovada',
    'Concluída': 'stage-concluida',
    'Recusada': 'stage-recusada',
    'Cancelada': 'stage-cancelada'
  };
  const stageClass = (stage) => STAGE_CLASS[stage] || 'stage-novo';

  // Etapas de verificação feitas pela equipe antes de entregar o animal.
  const CHECKLIST = [
    { key: 'interview', label: 'Entrevista com o adotante' },
    { key: 'visit', label: 'Visita à residência' },
    { key: 'documents', label: 'Documentos conferidos' },
    { key: 'term', label: 'Termo de adoção assinado' }
  ];

  // ================= Resgates =================
  // Situação da ocorrência. As duas primeiras são "em aberto".
  const RESCUE_STAGES = ['Pendente', 'Em atendimento', 'Concluído', 'Sem sucesso'];
  const OPEN_RESCUE_STAGES = ['Pendente', 'Em atendimento'];
  const PRIORITIES = ['Baixa', 'Média', 'Alta', 'Crítica'];

  const RESCUE_CLASS = {
    'Pendente': 'rescue-pendente',
    'Em atendimento': 'rescue-atendimento',
    'Concluído': 'rescue-concluido',
    'Sem sucesso': 'rescue-sem-sucesso'
  };
  const rescueClass = (stage) => RESCUE_CLASS[stage] || 'rescue-pendente';
  const priorityClass = (priority) => `priority-${String(priority).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()}`;

  // ================= Estoque =================
  // Regra principal: o saldo NUNCA é digitado. Ele é a soma das movimentações
  // (entradas menos saídas). Um lançamento errado não é apagado: recebe um estorno.
  const STOCK_CATEGORIES = ['Ração', 'Medicamento', 'Vacina', 'Higiene e limpeza', 'Utensílio'];
  const STOCK_UNITS = ['kg', 'g', 'L', 'mL', 'un'];
  const STOCK_REASONS = {
    entrada: { doacao: 'Doação recebida', compra: 'Compra', ajuste: 'Ajuste de inventário', estorno: 'Estorno' },
    saida: { consumo: 'Consumo', uso_animal: 'Uso em animal', perda: 'Perda / descarte', repasse: 'Repasse a outra ONG', ajuste: 'Ajuste de inventário', estorno: 'Estorno' }
  };
  const STOCK_STATUS = ['Em falta', 'Crítico', 'Baixo', 'Disponível']; // do mais grave ao normal
  const STOCK_STATUS_CLASS = {
    'Disponível': 'stock-disponivel',
    'Baixo': 'stock-baixo',
    'Crítico': 'stock-critico',
    'Em falta': 'stock-falta'
  };
  const stockClass = (status) => STOCK_STATUS_CLASS[status] || 'stock-disponivel';
  const EXPIRY_WARNING_DAYS = 30; // lote "vencendo" quando faltam até 30 dias
  const LOW_FACTOR = 1.5;         // "Baixo" = até 1,5 × o estoque mínimo
  const CONSUMPTION_DAYS = 30;    // janela usada no consumo médio

  // Quantidades com até 3 casas (evita 0.1 + 0.2 = 0.30000000000000004).
  const round3 = (n) => Math.round(n * 1000) / 1000;

  const isoToday = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  };
  const daysBetween = (from, to) => Math.round((Date.parse(`${to}T12:00:00`) - Date.parse(`${from}T12:00:00`)) / 864e5);

  // Calcula tudo o que é derivado das movimentações de UM item:
  // saldo por lote, saldo utilizável (sem vencidos), status, consumo médio e cobertura.
  // No back-end, este cálculo vira consultas SUM() na tabela de movimentações.
  function stockInfo(item, moves, today = isoToday()) {
    const own = moves.filter(m => m.itemId === item.id);
    let total = 0;
    const lotMap = {};

    own.forEach(m => {
      const sign = m.type === 'entrada' ? 1 : -1;
      total += sign * m.qty;
      m.lots.forEach(l => {
        const entry = lotMap[l.lot] || (lotMap[l.lot] = { lot: l.lot, expiry: l.expiry, qty: 0 });
        entry.qty += sign * l.qty;
      });
    });

    const lots = Object.values(lotMap)
      .map(l => {
        const daysLeft = daysBetween(today, l.expiry);
        const state = daysLeft < 0 ? 'vencido' : daysLeft <= EXPIRY_WARNING_DAYS ? 'vencendo' : 'ok';
        return { ...l, qty: round3(l.qty), daysLeft, state };
      })
      .filter(l => l.qty > 0)
      .sort((a, b) => a.expiry.localeCompare(b.expiry)); // ordem FEFO: vence primeiro, sai primeiro

    total = round3(total);
    const expired = round3(lots.filter(l => l.state === 'vencido').reduce((s, l) => s + l.qty, 0));
    const usable = round3(total - expired);

    // Consumo real: só consumo e uso em animal (perda, repasse e ajuste não contam),
    // ignorando lançamentos que foram estornados.
    const consumed = own
      .filter(m => m.type === 'saida' && (m.reason === 'consumo' || m.reason === 'uso_animal') && !m.reversedBy)
      .filter(m => { const d = daysBetween(m.date, today); return d >= 0 && d < CONSUMPTION_DAYS; })
      .reduce((s, m) => s + m.qty, 0);
    const dailyUse = consumed / CONSUMPTION_DAYS;
    const coverageDays = dailyUse > 0 ? Math.floor(usable / dailyUse) : null;

    let status = 'Disponível';
    if (usable <= 0) status = 'Em falta';
    else if (usable < item.min) status = 'Crítico';
    else if (usable <= item.min * LOW_FACTOR) status = 'Baixo';

    const nextLot = lots.find(l => l.state !== 'vencido');
    return {
      total, usable, expired, lots, status, dailyUse, coverageDays,
      nextExpiry: nextLot?.expiry ?? '',
      expiringLots: lots.filter(l => l.state === 'vencendo'),
      expiredLots: lots.filter(l => l.state === 'vencido'),
      moveCount: own.length
    };
  }

  // Itens que precisam de reposição (usado no menu lateral e no dashboard).
  function stockAlerts(items, moves) {
    const active = items.filter(i => i.active);
    const infos = active.map(item => ({ item, info: stockInfo(item, moves) }));
    return {
      restock: infos.filter(x => x.info.status === 'Em falta' || x.info.status === 'Crítico'),
      expiring: infos.filter(x => x.info.expiringLots.length),
      expired: infos.filter(x => x.info.expiredLots.length)
    };
  }

  // ================= Voluntários e equipe =================
  // Interessado = chegou pelo formulário e aguarda contato da equipe.
  const VOLUNTEER_STATUS = ['Interessado', 'Ativo', 'Inativo'];
  const VOLUNTEER_CLASS = { 'Interessado': 'volunteer-interessado', 'Ativo': 'volunteer-ativo', 'Inativo': 'volunteer-inativo' };
  const volunteerClass = (status) => VOLUNTEER_CLASS[status] || 'volunteer-interessado';

  const ROLES = ['Voluntário', 'Coordenação', 'Veterinário(a)', 'Administração'];
  const SKILLS = ['Resgate', 'Cuidados e limpeza', 'Cuidados veterinários', 'Transporte', 'Lar temporário', 'Eventos e feiras', 'Redes sociais', 'Arrecadação'];
  const DAYS = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
  const SHIFTS = ['Manhã', 'Tarde', 'Noite'];

  // ================= Doações e despesas =================
  const ORIGINS = ['Pessoa física', 'Pessoa jurídica'];
  const DONATION_TYPES = ['Financeira', 'Material'];
  const PAYMENT_METHODS = ['PIX', 'Dinheiro', 'Transferência', 'Cartão', 'Boleto'];
  const UNITS = ['kg', 'un', 'L', 'mL']; // as mesmas unidades do módulo de Estoque (artigo)
  const EXPENSE_CATEGORIES = ['Veterinário', 'Medicamentos', 'Ração e alimentação', 'Higiene e limpeza', 'Transporte', 'Manutenção', 'Outros'];

  // ================= Relatório técnico =================
  // Dados que não vêm de outro módulo: identificação da ONG, parceria com o poder
  // público, metas mensais e a análise escrita pela equipe em cada período.
  // Os valores ficam no banco (tabelas relatorio_configuracao e relatorio_analises);
  // este é só o formato, usado enquanto nada foi configurado.
  const REPORT_DEFAULT = {
    org: { name: '', cnpj: '', address: '', city: '', phone: '', email: '', legalRep: '', legalRole: '', vetName: '', vetRegistry: '', dpoName: '', dpoEmail: '' },
    partnership: { publicFunding: false, instrument: '', grantor: '', object: '', start: '', end: '' },
    // Metas MENSAIS: o relatório calcula a meta proporcional ao período escolhido.
    goals: { rescues: 0, adoptions: 0, vaccines: 0, healthCare: 0 },
    narratives: {} // análise da equipe, guardada por período ("2026-01-01_2026-12-31")
  };

  // --- Veterinários: lista do cadastro (/api/veterinarios) ---
  // A tela de cadastro atualiza esta lista e avisa as páginas com o evento "pawsafe:veterinarios".
  const VET_BONDS = ['Equipe da organização', 'Voluntário(a)', 'Clínica parceira', 'Serviço público'];
  const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA',
    'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];
  let vets = [];
  const loadVets = () => structuredClone(vets);
  function setVets(list) {
    vets = structuredClone(list);
    document.dispatchEvent(new CustomEvent('pawsafe:veterinarios', { detail: loadVets() }));
  }
  const vetLabel = (vet) => (vet ? `${vet.name} · ${vet.registry}` : '');
  // Busca a lista no servidor uma vez (ou força com recarregar=true).
  async function fetchVets(recarregar = false) {
    if (vets.length && !recarregar) return loadVets();
    if (typeof Api === 'undefined') return [];
    try { setVets(await Api.get('/veterinarios')); } catch (e) { /* segue com o que tem */ }
    return loadVets();
  }

  // --- Ajustes no que vem do servidor ---
  // Foto enviada vem como photoPath (rota protegida da API): vira URL completa.
  function normalizeServerAnimal(animal) {
    const a = { vaccines: [], history: [], weights: [], ...animal };
    if (a.photoPath && typeof Api !== 'undefined') a.photo = `${Api.base}/api${a.photoPath}`;
    delete a.photoPath;
    return a;
  }
  // Documentos do adotante: o servidor manda o caminho da rota protegida; aqui vira o endereço completo.
  function normalizeServerAdopter(adopter) {
    const p = { ...adopter, documents: (adopter.documents || []).map(d => ({ ...d })) };
    p.documents.forEach(d => {
      if (d.path && typeof Api !== 'undefined') d.url = `${Api.base}/api${d.path}`;
      delete d.path;
    });
    return p;
  }
  // Configuração do relatório: completa com o formato padrão (campos sempre presentes).
  function normalizeReport(saved = {}) {
    const base = structuredClone(REPORT_DEFAULT);
    return {
      org: { ...base.org, ...saved.org },
      partnership: { ...base.partnership, ...saved.partnership },
      goals: { ...base.goals, ...saved.goals },
      narratives: { ...saved.narratives }
    };
  }

  // ================= Dados vindos do servidor (só em memória) =================
  // nome -> [rota da API, ajuste do que vem, valor quando o perfil não tem acesso]
  const FONTES = {
    animals: ['/animais', (l) => l.map(normalizeServerAnimal), []],
    adopters: ['/adotantes', (l) => l.map(normalizeServerAdopter), []],
    adoptions: ['/adocoes', null, []],
    rescues: ['/resgates', null, []],
    team: ['/voluntarios/equipe', null, []],       // só id e nome de quem está ativo (resgates)
    volunteers: ['/voluntarios', null, []],
    volunteerSummary: ['/voluntarios/resumo', null, { active: 0, pending: 0 }], // números do painel
    stockItems: ['/estoque/itens', null, []],
    stockMoves: ['/estoque/movimentacoes', null, []],
    donations: ['/doacoes', null, []],
    expenses: ['/despesas', null, []],
    budgets: ['/financeiro/orcamento', null, {}],
    opening: ['/financeiro/saldo-inicial', null, { amount: 0, date: '' }],
    report: ['/relatorio/configuracao', normalizeReport, REPORT_DEFAULT]
  };

  const memoria = {};   // nome -> valor já recebido
  const buscando = {};  // nome -> Promise em andamento (duas partes da tela pedem a mesma lista uma vez só)

  function carregarUm(nome, recarregar) {
    const fonte = FONTES[nome];
    if (!fonte) return Promise.reject(new Error(`Lista desconhecida: ${nome}`));
    if (!recarregar && nome in memoria) return Promise.resolve();
    if (buscando[nome]) return buscando[nome];
    const [rota, ajustar, semAcesso] = fonte;
    buscando[nome] = Api.get(rota)
      .then((valor) => { memoria[nome] = ajustar ? ajustar(valor) : valor; })
      .catch((erro) => {
        // Perfil sem acesso a esta parte: segue com a lista vazia.
        if (erro.status === 403) { memoria[nome] = structuredClone(semAcesso); return; }
        throw erro;
      })
      .finally(() => { delete buscando[nome]; });
    return buscando[nome];
  }

  /** Busca no servidor as listas pedidas (as que já vieram não são buscadas de novo). */
  const carregar = (nomes, { recarregar = false } = {}) =>
    Promise.all([...new Set(nomes)].map(nome => carregarUm(nome, recarregar)));

  const ler = (nome) => structuredClone(nome in memoria ? memoria[nome] : FONTES[nome][2]);
  /** Atualiza a cópia em memória (depois de gravar na API). */
  const set = (nome, valor) => { memoria[nome] = structuredClone(valor); };

  /**
   * Monta a página: espera a sessão (PawAuth.pronto), o menu (PawMenu.pronto) e as
   * listas pedidas. "nomes" pode ser uma função, para pedir só o que o perfil vê.
   */
  async function iniciar(nomes, montar) {
    try {
      if (typeof PawAuth !== 'undefined') await PawAuth.pronto;
      const lista = typeof nomes === 'function' ? nomes() : nomes;
      await Promise.all([carregar(lista), typeof PawMenu !== 'undefined' ? PawMenu.pronto : null]);
    } catch (erro) {
      if (typeof PawAuth !== 'undefined') PawAuth.mostrarFalha(PawAuth.mensagemDeErro(erro));
      return;
    }
    try {
      montar();
    } finally {
      document.documentElement.classList.remove('pawsafe-carregando');
    }
  }

  return {
    STATUS, SPECIES, statusClass,
    ADOPTION_STAGES, ACTIVE_STAGES, CHECKLIST, stageClass,
    RESCUE_STAGES, OPEN_RESCUE_STAGES, PRIORITIES, rescueClass, priorityClass,
    VOLUNTEER_STATUS, ROLES, SKILLS, DAYS, SHIFTS, volunteerClass,
    ORIGINS, DONATION_TYPES, PAYMENT_METHODS, UNITS, EXPENSE_CATEGORIES,
    STOCK_CATEGORIES, STOCK_UNITS, STOCK_REASONS, STOCK_STATUS, stockClass,
    EXPIRY_WARNING_DAYS, CONSUMPTION_DAYS, round3, stockInfo, stockAlerts,
    iniciar, carregar, set,
    normalizeServerAnimal, normalizeServerAdopter, normalizeReport,
    loadAnimals: () => ler('animals'),
    loadAdopters: () => ler('adopters'),
    loadAdoptions: () => ler('adoptions'),
    loadRescues: () => ler('rescues'),
    loadTeam: () => ler('team'),
    loadStockItems: () => ler('stockItems'),
    loadStockMoves: () => ler('stockMoves'),
    loadVolunteers: () => ler('volunteers'),
    loadVolunteerSummary: () => ler('volunteerSummary'),
    loadDonations: () => ler('donations'),
    loadExpenses: () => ler('expenses'),
    loadBudgets: () => ler('budgets'),
    loadOpening: () => ler('opening'),
    loadReportConfig: () => normalizeReport(ler('report')),
    VET_BONDS, UFS, loadVets, setVets, vetLabel, fetchVets
  };
})();
