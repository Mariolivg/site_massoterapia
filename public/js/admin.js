(function () {
  var $ = function (s) { return document.querySelector(s); };
  var estado = { config: null, servicos: [] };

  // ---------- utilidades ----------
  function el(tag, classe, texto) {
    var e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto !== undefined) e.textContent = texto;
    return e;
  }
  function botao(texto, classe, aoClicar) {
    var b = el('button', classe, texto);
    b.type = 'button';
    b.addEventListener('click', aoClicar);
    return b;
  }
  function brl(centavos) {
    return (centavos / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  }
  function reaisParaCentavos(texto) {
    var s = String(texto).replace(/[^\d,.-]/g, '');
    if (s.indexOf(',') !== -1) s = s.replace(/\./g, '').replace(',', '.');
    var n = Number(s);
    return Number.isFinite(n) && s !== '' ? Math.round(n * 100) : NaN;
  }
  function diaExtenso(data) { // "2026-11-09"
    var d = data.split('-').map(Number);
    var t = new Date(d[0], d[1] - 1, d[2]).toLocaleDateString('pt-BR', { weekday: 'long', day: '2-digit', month: 'long' });
    return t.charAt(0).toUpperCase() + t.slice(1);
  }
  function dataBr(inicio) {
    var d = inicio.slice(0, 10).split('-');
    return d[2] + '/' + d[1] + '/' + d[0];
  }
  function duracao(min) {
    var h = Math.floor(min / 60), m = min % 60;
    return (h ? h + 'h' : '') + (m ? (h ? ' ' : '') + m + 'min' : (h ? '' : '0min'));
  }
  function aviso(msg, tipo) {
    var a = $('#aviso');
    a.textContent = msg;
    a.className = 'alert alert-' + (tipo || 'danger');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
  function limparAviso() { $('#aviso').className = 'alert d-none'; }

  async function api(url, metodo, corpo) {
    var init = { method: metodo || 'GET', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' } };
    if (corpo !== undefined) init.body = JSON.stringify(corpo);
    var r = await fetch(url, init);
    var dados = await r.json().catch(function () { return {}; });
    if (r.status === 401) { location.href = 'telalogin.html?next=admin.html'; throw new Error('sem login'); }
    if (!r.ok) throw new Error(dados.erro || 'Algo deu errado. Tente novamente.');
    return dados;
  }
  function somarDias(data, n) {
    var d = data.split('-').map(Number);
    var x = new Date(Date.UTC(d[0], d[1] - 1, d[2] + n));
    return x.toISOString().slice(0, 10);
  }

  // ---------- abas ----------
  function abrirAba(nome) {
    document.querySelectorAll('.aba').forEach(function (b) { b.classList.toggle('ativa', b.dataset.aba === nome); });
    ['agenda', 'ganhos', 'clientes', 'horarios', 'site', 'folgas', 'servicos', 'conta'].forEach(function (a) { $('#aba-' + a).classList.toggle('d-none', a !== nome); });
    limparAviso();
    if (nome === 'agenda') carregarAgenda();
    if (nome === 'ganhos') carregarGanhos();
    if (nome === 'clientes') carregarClientes();
    if (nome === 'horarios') { carregarHorariosAtendimento(); carregarFerias(); }
    if (nome === 'site') carregarSite();
    if (nome === 'folgas') carregarFolgas();
    if (nome === 'servicos') carregarServicos();
  }

  // ---------- AGENDA ----------
  function fmtTel(tel) { // 51999998888 -> (51) 99999-8888
    if (tel && tel.length === 11) return '(' + tel.slice(0, 2) + ') ' + tel.slice(2, 7) + '-' + tel.slice(7);
    if (tel && tel.length === 10) return '(' + tel.slice(0, 2) + ') ' + tel.slice(2, 6) + '-' + tel.slice(6);
    return tel || '';
  }
  function linkWhats(tel) {
    if (!tel || (tel.length !== 10 && tel.length !== 11)) return null;
    return 'https://wa.me/55' + tel;
  }

  // Mensagem de lembrete pronta (a Kemily só confere e envia)
  function mensagemLembrete(ag) {
    var c = estado.config || {};
    return 'Olá, ' + ag.cliente.split(' ')[0] + '! Passando para lembrar da sua sessão de ' + ag.servico +
      ' em ' + diaExtenso(ag.inicio.slice(0, 10)).toLowerCase() + ' às ' + ag.inicio.slice(11) +
      (c.endereco ? ', na ' + c.endereco : '') + '.' +
      (c.antecedenciaCancelarHoras ? ' Se precisar remarcar, me avise com pelo menos ' + c.antecedenciaCancelarHoras + 'h de antecedência.' : '') +
      ' Até lá! Kemily';
  }

  // Botão que abre o WhatsApp com o lembrete e guarda que foi enviado
  function botaoLembrete(ag) {
    var wa = linkWhats(ag.telefone);
    var enviado = !!ag.lembrete_em;
    var a = el('a', 'btn btn-sm ' + (enviado ? 'btn-success' : 'btn-outline-success'));
    a.href = wa + '?text=' + encodeURIComponent(mensagemLembrete(ag));
    a.target = '_blank'; a.rel = 'noopener';
    a.title = enviado
      ? 'Lembrete enviado em ' + dataBr(ag.lembrete_em) + ' às ' + ag.lembrete_em.slice(11) + '. Clique para abrir de novo.'
      : 'Abrir o WhatsApp com a mensagem de lembrete pronta';
    var ic = el('i', 'bi ' + (enviado ? 'bi-check2-all' : 'bi-whatsapp')); ic.setAttribute('aria-hidden', 'true');
    a.appendChild(ic);
    a.appendChild(document.createTextNode(enviado ? ' Lembrete enviado' : ' Enviar lembrete'));
    a.addEventListener('click', function () { // o link abre o WhatsApp; aqui só anotamos que foi enviado
      api('/api/admin/agendamentos/' + ag.id + '/lembrete', 'POST', {}).then(carregarAgenda).catch(function () {});
    });
    return a;
  }

  async function carregarLembretes() {
    var caixa = $('#lembretes'), lista = $('#lista-lembretes');
    try {
      var r = await api('/api/admin/lembretes');
      lista.textContent = '';
      caixa.classList.toggle('d-none', !r.lembretes.length);
      $('#lembretes-qtd').textContent = r.lembretes.length ? '(' + r.lembretes.length + ')' : '';
      r.lembretes.forEach(function (ag) {
        var linha = el('div', 'd-flex flex-wrap align-items-center justify-content-between gap-2 py-1 border-top');
        var txt = el('div', 'small');
        txt.appendChild(el('strong', '', diaExtenso(ag.inicio.slice(0, 10)) + ' · ' + ag.inicio.slice(11) + '  '));
        txt.appendChild(document.createTextNode(ag.cliente + ' · ' + ag.servico));
        linha.appendChild(txt);
        linha.appendChild(botaoLembrete(ag));
        lista.appendChild(linha);
      });
    } catch (e) { if (e.message !== 'sem login') caixa.classList.add('d-none'); }
  }

  function cartaoSessao(ag, pendente) {
    var card = el('div', 'card mb-2 sessao' + (ag.status === 'concluido' ? ' concluido' : '') + (pendente ? ' pendente' : ''));
    var corpo = el('div', 'card-body py-2');
    var linha = el('div', 'd-flex flex-wrap justify-content-between align-items-center gap-2');

    var info = el('div');
    var topo = el('div');
    topo.appendChild(el('strong', '', (pendente ? dataBr(ag.inicio) + ' · ' : '') + ag.inicio.slice(11) + '–' + ag.fim.slice(11) + '  '));
    topo.appendChild(document.createTextNode(ag.cliente));
    info.appendChild(topo);
    var sub = el('div', 'small text-muted', ag.servico + ' · ' + brl(ag.preco_centavos));
    var wa = linkWhats(ag.telefone);
    if (wa) {
      sub.appendChild(document.createTextNode(' · '));
      var a = el('a', '', fmtTel(ag.telefone));
      a.href = wa; a.target = '_blank'; a.rel = 'noopener';
      sub.appendChild(a);
    }
    info.appendChild(sub);
    if (ag.observacoes) {
      var obs = el('div', 'observacoes-cliente mt-1');
      var icone = el('i', 'bi bi-info-circle me-1'); icone.setAttribute('aria-hidden', 'true');
      obs.appendChild(icone);
      obs.appendChild(el('strong', '', 'Informações da cliente: '));
      obs.appendChild(document.createTextNode(ag.observacoes));
      info.appendChild(obs);
    }

    var acoes = el('div', 'd-flex flex-wrap gap-1');
    if (ag.status === 'concluido') {
      acoes.appendChild(el('span', 'badge text-bg-secondary', 'Realizada'));
    } else {
      if (wa && !pendente) acoes.appendChild(botaoLembrete(ag));
      acoes.appendChild(botao('Realizada', 'btn btn-sm btn-outline-success', async function () {
        try { await api('/api/admin/agendamentos/' + ag.id + '/concluir', 'POST', {}); await carregarAgenda(); }
        catch (e) { aviso(e.message); }
      }));
      acoes.appendChild(botao('Remarcar', 'btn btn-sm btn-outline-verde', function () { abrirRemarcar(card, ag); }));
      acoes.appendChild(botao('Cancelar', 'btn btn-sm btn-outline-danger', async function () {
        if (!window.confirm('Cancelar a sessão de ' + ag.cliente + ' (' + dataBr(ag.inicio) + ' às ' + ag.inicio.slice(11) + ')?\nAvise a cliente pelo WhatsApp.')) return;
        try { await api('/api/admin/agendamentos/' + ag.id + '/cancelar', 'POST', {}); await carregarAgenda(); }
        catch (e) { aviso(e.message); }
      }));
    }
    linha.appendChild(info); linha.appendChild(acoes);
    corpo.appendChild(linha);
    card.appendChild(corpo);
    return card;
  }

  function abrirRemarcar(card, ag) {
    var existente = card.querySelector('.remarcar');
    if (existente) { existente.remove(); return; }
    var box = el('div', 'remarcar d-flex flex-wrap align-items-end gap-2 mt-2 pt-2 border-top');
    var d = el('input', 'form-control form-control-sm'); d.type = 'date'; d.style.maxWidth = '160px'; d.value = ag.inicio.slice(0, 10);
    var h = el('input', 'form-control form-control-sm'); h.type = 'time'; h.style.maxWidth = '120px'; h.value = ag.inicio.slice(11);
    box.appendChild(d); box.appendChild(h);
    box.appendChild(botao('Mover', 'btn btn-sm btn-primary', async function () {
      if (!d.value || !h.value) { aviso('Escolha o dia e a hora.'); return; }
      try {
        var r = await api('/api/admin/agendamentos/' + ag.id + '/remarcar', 'POST', { inicio: d.value + 'T' + h.value });
        await carregarAgenda();
        aviso(r.avisos && r.avisos.length ? 'Remarcado. Atenção: ' + r.avisos.join(' ') : 'Sessão remarcada.', r.avisos && r.avisos.length ? 'warning' : 'success');
      } catch (e) { aviso(e.message); }
    }));
    box.appendChild(botao('Fechar', 'btn btn-sm btn-link', function () { box.remove(); }));
    card.querySelector('.card-body').appendChild(box);
  }

  async function carregarAgenda() {
    var de = $('#de').value, ate = $('#ate').value;
    var q = '?' + (de ? 'de=' + de : '') + (ate ? '&ate=' + ate : '');
    try {
      var r = await api('/api/admin/agenda' + q);

      carregarLembretes();
      var pend = $('#pendentes'), listaP = $('#lista-pendentes');
      listaP.textContent = '';
      pend.classList.toggle('d-none', !r.pendentes.length);
      r.pendentes.forEach(function (ag) { listaP.appendChild(cartaoSessao(ag, true)); });

      var caixa = $('#agenda');
      caixa.textContent = '';
      var futuros = r.agendamentos.filter(function (a) { return !(a.status === 'agendado' && r.pendentes.some(function (p) { return p.id === a.id; })); });
      if (!futuros.length) {
        caixa.appendChild(el('p', 'text-muted', 'Nenhuma sessão neste período.'));
        return;
      }
      var diaAtual = '';
      futuros.forEach(function (ag) {
        var dia = ag.inicio.slice(0, 10);
        if (dia !== diaAtual) { diaAtual = dia; caixa.appendChild(el('h2', 'dia-titulo', diaExtenso(dia))); }
        caixa.appendChild(cartaoSessao(ag, false));
      });
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  // ----- novo agendamento -----
  function selecionarTipoCliente() {
    var nova = $('#tc-nova').checked;
    $('#bloco-nova').classList.toggle('d-none', !nova);
    $('#bloco-existente').classList.toggle('d-none', nova);
    if (!nova) buscarClientes();
  }

  var temporizadorBusca = null;
  async function buscarClientes() {
    var sel = $('#sel-cliente');
    try {
      var lista = await api('/api/admin/clientes?q=' + encodeURIComponent($('#busca-cliente').value));
      sel.textContent = '';
      if (!lista.length) { var o = el('option', '', 'Nenhuma cliente encontrada'); o.value = ''; sel.appendChild(o); return; }
      lista.forEach(function (c) {
        var o = el('option', '', c.nome + (c.telefone ? ' · ' + c.telefone : '') + (c.email ? ' · ' + c.email : ''));
        o.value = c.id; sel.appendChild(o);
      });
    } catch (e) { aviso(e.message); }
  }

  async function salvarNovo() {
    limparAviso();
    var corpo = { servico_id: Number($('#n-servico').value), inicio: $('#n-data').value + 'T' + $('#n-hora').value };
    if (!$('#n-data').value || !$('#n-hora').value) { aviso('Escolha o dia e a hora.'); return; }
    if ($('#tc-nova').checked) {
      corpo.cliente_nome = $('#n-nome').value;
      corpo.cliente_telefone = $('#n-telefone').value;
    } else {
      corpo.cliente_id = Number($('#sel-cliente').value);
      if (!corpo.cliente_id) { aviso('Escolha a cliente.'); return; }
    }
    var valor = $('#n-valor').value.trim();
    if (valor) {
      var c = reaisParaCentavos(valor);
      if (Number.isNaN(c) || c < 0) { aviso('Valor inválido.'); return; }
      corpo.preco_centavos = c;
    }
    try {
      var r = await api('/api/admin/agendamentos', 'POST', corpo);
      var av = r.agendamento.avisos;
      $('#form-novo').classList.add('d-none');
      $('#n-nome').value = ''; $('#n-telefone').value = ''; $('#n-valor').value = '';
      $('#de').value = $('#n-data').value < $('#de').value ? $('#n-data').value : $('#de').value;
      if ($('#n-data').value > $('#ate').value) $('#ate').value = $('#n-data').value;
      await carregarAgenda();
      aviso(av.length ? 'Agendado. Atenção: ' + av.join(' ') : 'Agendamento salvo.', av.length ? 'warning' : 'success');
    } catch (e) { aviso(e.message); }
  }

  // ---------- GANHOS ----------
  function preencherMeses() {
    var sel = $('#mes');
    var hoje = estado.config.hoje.split('-').map(Number);
    for (var i = -12; i <= 2; i++) {
      var d = new Date(hoje[0], hoje[1] - 1 + i, 1);
      var v = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
      var o = el('option', '', d.toLocaleDateString('pt-BR', { month: 'long', year: 'numeric' }));
      o.value = v;
      if (i === 0) o.selected = true;
      sel.appendChild(o);
    }
  }

  function indicador(valor, rotulo) {
    var col = el('div', 'col-6 col-md-4');
    var box = el('div', 'indicador');
    box.appendChild(el('div', 'valor', valor));
    box.appendChild(el('div', 'rotulo', rotulo));
    col.appendChild(box);
    return col;
  }

  async function carregarGanhos() {
    try {
      var r = await api('/api/admin/resumo?mes=' + $('#mes').value);
      var ind = $('#indicadores');
      ind.textContent = '';
      ind.appendChild(indicador(brl(r.recebido_centavos), 'Recebido (atendimentos realizados)'));
      ind.appendChild(indicador(brl(r.previsto_centavos), 'Previsto (' + r.atendimentos_agendados + ' sessões ainda agendadas)'));
      ind.appendChild(indicador(String(r.atendimentos_concluidos), 'Atendimentos realizados'));
      ind.appendChild(indicador(duracao(r.minutos_trabalhados), 'Tempo de atendimento'));
      ind.appendChild(indicador(String(r.cancelados), 'Cancelamentos'));
      ind.appendChild(indicador(r.atendimentos_concluidos ? brl(Math.round(r.recebido_centavos / r.atendimentos_concluidos)) : '—', 'Valor médio por atendimento'));

      var caixa = $('#por-servico');
      caixa.textContent = '';
      if (!r.por_servico.length) { caixa.appendChild(el('p', 'text-muted', 'Nenhum atendimento realizado neste mês ainda.')); return; }
      var tabela = el('table', 'table table-sm bg-white');
      var cab = el('tr');
      ['Serviço', 'Atendimentos', 'Total'].forEach(function (t, i) { cab.appendChild(el('th', i ? 'text-end' : '', t)); });
      var thead = el('thead'); thead.appendChild(cab); tabela.appendChild(thead);
      var tb = el('tbody');
      r.por_servico.forEach(function (s) {
        var tr = el('tr');
        tr.appendChild(el('td', '', s.servico));
        tr.appendChild(el('td', 'text-end', String(s.atendimentos)));
        tr.appendChild(el('td', 'text-end', brl(s.centavos)));
        tb.appendChild(tr);
      });
      tabela.appendChild(tb);
      caixa.appendChild(tabela);
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  // ---------- CLIENTES ----------
  function marcarParaCliente(c) {
    abrirAba('agenda');
    $('#form-novo').classList.remove('d-none');
    $('#tc-existente').checked = true;
    selecionarTipoCliente();
    $('#busca-cliente').value = c.nome;
    buscarClientes().then(function () { $('#sel-cliente').value = String(c.id); });
    $('#form-novo').scrollIntoView({ behavior: 'smooth' });
  }

  async function redefinirSenha(c) {
    if (!window.confirm('Gerar uma senha temporária para ' + c.nome + '?\nEla será desconectada e a senha antiga deixa de valer.')) return;
    try {
      var r = await api('/api/admin/clientes/' + c.id + '/redefinir-senha', 'POST', {});
      var caixa = $('#senha-temp');
      caixa.textContent = '';
      caixa.appendChild(document.createTextNode('Senha temporária de ' + c.nome + ': '));
      caixa.appendChild(el('strong', '', r.senha_temporaria));
      caixa.appendChild(document.createTextNode(' \u2014 envie para ela e peça para trocar em \u201cMinha conta\u201d. '));
      var wa = linkWhats(c.telefone);
      if (wa) {
        var a = el('a', 'btn btn-sm btn-success ms-1', 'Enviar pelo WhatsApp');
        a.href = wa + '?text=' + encodeURIComponent('Olá, ' + c.nome.split(' ')[0] + '! Sua nova senha temporária do site é: ' + r.senha_temporaria + ' . Depois de entrar, troque em "Minha conta". Kemily');
        a.target = '_blank'; a.rel = 'noopener';
        caixa.appendChild(a);
      }
      caixa.classList.remove('d-none');
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (e) { aviso(e.message); }
  }

  var temporizadorClientes = null;
  async function carregarClientes() {
    try {
      var lista = await api('/api/admin/clientes?q=' + encodeURIComponent($('#busca-clientes').value));
      var caixa = $('#lista-clientes');
      caixa.textContent = '';
      if (!lista.length) { caixa.appendChild(el('p', 'text-muted', 'Nenhuma cliente encontrada.')); return; }
      lista.forEach(function (c) {
        var card = el('div', 'card mb-2');
        var corpo = el('div', 'card-body py-2 d-flex flex-wrap justify-content-between align-items-center gap-2');
        var info = el('div');
        var topo = el('div');
        topo.appendChild(el('strong', '', c.nome));
        if (!c.tem_conta) topo.appendChild(el('span', 'badge text-bg-light border ms-2', 'sem conta no site'));
        info.appendChild(topo);
        var linha = el('div', 'small text-muted');
        var wa = linkWhats(c.telefone);
        if (wa) { var t = el('a', '', fmtTel(c.telefone)); t.href = wa; t.target = '_blank'; t.rel = 'noopener'; linha.appendChild(t); }
        else linha.appendChild(document.createTextNode(c.telefone || 'sem telefone'));
        if (c.email) linha.appendChild(document.createTextNode(' \u00b7 ' + c.email));
        info.appendChild(linha);
        if (c.observacoes) {
          var obsC = el('div', 'observacoes-cliente my-1');
          obsC.appendChild(el('strong', '', 'Informações importantes: '));
          obsC.appendChild(document.createTextNode(c.observacoes));
          info.appendChild(obsC);
        }
        info.appendChild(el('div', 'small', c.sessoes + (c.sessoes === 1 ? ' sessão realizada' : ' sessões realizadas') +
          (c.proxima ? ' \u00b7 próxima: ' + dataBr(c.proxima) + ' às ' + c.proxima.slice(11) : '')));
        var acoes = el('div', 'd-flex flex-wrap gap-1');
        acoes.appendChild(botao('Marcar sessão', 'btn btn-sm btn-outline-verde', function () { marcarParaCliente(c); }));
        if (c.tem_conta) acoes.appendChild(botao('Redefinir senha', 'btn btn-sm btn-outline-secondary', function () { redefinirSenha(c); }));
        corpo.appendChild(info); corpo.appendChild(acoes);
        card.appendChild(corpo);
        caixa.appendChild(card);
      });
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  // ---------- HORÁRIOS DE ATENDIMENTO ----------
  var ORDEM_SEMANA = [1, 2, 3, 4, 5, 6, 0]; // começa na segunda
  var NOME_DIA = ['Domingo', 'Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sábado'];
  var linhasHorario = {}; // dia da semana -> campos da tela

  function campoHora(valor, rotulo) {
    var i = el('input', 'form-control form-control-sm');
    i.type = 'time'; i.value = valor || ''; i.step = 900; i.setAttribute('aria-label', rotulo);
    return i;
  }

  function desenharHorarios(dias) {
    var caixa = $('#lista-horarios');
    caixa.textContent = '';
    linhasHorario = {};
    var porDia = {};
    dias.forEach(function (d) { porDia[d.dia] = d; });

    ORDEM_SEMANA.forEach(function (n) {
      var d = porDia[n];
      var linha = el('div', 'linha-dia d-flex flex-wrap align-items-center gap-3');

      var cab = el('div', 'form-check form-switch nome-dia');
      var chave = el('input', 'form-check-input'); chave.type = 'checkbox'; chave.id = 'dia-' + n; chave.checked = d.ativo; chave.setAttribute('role', 'switch');
      var rot = el('label', 'form-check-label', NOME_DIA[n]); rot.htmlFor = chave.id;
      cab.appendChild(chave); cab.appendChild(rot);

      var horas = el('div', 'd-flex flex-wrap align-items-center gap-2');
      var abre = campoHora(d.abre, 'Começa às'), fecha = campoHora(d.fecha, 'Termina às');
      horas.appendChild(el('span', 'small text-muted', 'Das'));
      horas.appendChild(abre);
      horas.appendChild(el('span', 'small text-muted', 'às'));
      horas.appendChild(fecha);

      var pausa = el('div', 'd-flex flex-wrap align-items-center gap-2');
      var pIni = campoHora(d.pausa_ini, 'Pausa começa às'), pFim = campoHora(d.pausa_fim, 'Pausa termina às');
      pausa.appendChild(el('span', 'small text-muted', 'Pausa (opcional) das'));
      pausa.appendChild(pIni);
      pausa.appendChild(el('span', 'small text-muted', 'às'));
      pausa.appendChild(pFim);
      var limpar = botao('Sem pausa', 'btn btn-sm btn-link text-muted', function () { pIni.value = ''; pFim.value = ''; });
      pausa.appendChild(limpar);

      var fechado = el('span', 'text-muted small', 'Não atende neste dia');

      function atualizar() {
        var ligado = chave.checked;
        linha.classList.toggle('desligado', !ligado);
        horas.classList.toggle('d-none', !ligado);
        pausa.classList.toggle('d-none', !ligado);
        fechado.classList.toggle('d-none', ligado);
      }
      chave.addEventListener('change', atualizar);

      linha.appendChild(cab); linha.appendChild(horas); linha.appendChild(pausa); linha.appendChild(fechado);
      atualizar();
      caixa.appendChild(linha);
      linhasHorario[n] = { chave: chave, abre: abre, fecha: fecha, pIni: pIni, pFim: pFim };
    });
  }

  async function carregarHorariosAtendimento() {
    $('#aviso-horarios').classList.add('d-none');
    try {
      var r = await api('/api/admin/expediente');
      desenharHorarios(r.dias);
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  function copiarHorario() {
    var ligados = ORDEM_SEMANA.filter(function (n) { return linhasHorario[n].chave.checked; });
    if (ligados.length < 2) { aviso('Ligue pelo menos dois dias para copiar o horário.', 'warning'); return; }
    var origem = linhasHorario[ligados[0]];
    ligados.slice(1).forEach(function (n) {
      var l = linhasHorario[n];
      l.abre.value = origem.abre.value; l.fecha.value = origem.fecha.value;
      l.pIni.value = origem.pIni.value; l.pFim.value = origem.pFim.value;
    });
    aviso('Horário de ' + NOME_DIA[ligados[0]].toLowerCase() + ' copiado para os outros dias ligados. Clique em "Salvar horários" para confirmar.', 'info');
  }

  async function salvarHorarios() {
    limparAviso();
    var caixaAviso = $('#aviso-horarios');
    caixaAviso.classList.add('d-none');
    var dias = [];
    for (var n = 0; n <= 6; n++) {
      var l = linhasHorario[n];
      if (!l) { aviso('Os horários ainda não carregaram. Tente de novo.'); return; }
      dias.push({ dia: n, ativo: l.chave.checked, abre: l.abre.value, fecha: l.fecha.value, pausa_ini: l.pIni.value, pausa_fim: l.pFim.value });
    }
    if (!dias.some(function (d) { return d.ativo; }) &&
        !window.confirm('Nenhum dia está ligado: o site não vai oferecer nenhum horário para as clientes.\nSalvar mesmo assim?')) return;
    try {
      var r = await api('/api/admin/expediente', 'PUT', { dias: dias });
      desenharHorarios(r.dias);
      estado.config = await api('/api/config'); // o painel também passa a usar os horários novos
      if (r.conflitos.length) {
        caixaAviso.textContent = 'Horários salvos. Mas estas clientes já estavam marcadas em horários que deixaram de fazer parte do seu atendimento. Remarque ou avise: ' +
          r.conflitos.map(function (c) { return c.cliente + ' (' + dataBr(c.inicio) + ' ' + c.inicio.slice(11) + ')'; }).join('; ') + '.';
        caixaAviso.classList.remove('d-none');
        window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
      } else {
        aviso('Horários de atendimento salvos. O site já está oferecendo os novos horários.', 'success');
      }
    } catch (e) { aviso(e.message); }
  }

  // ---------- FOLGAS ----------
  async function carregarFolgas() {
    try {
      var lista = await api('/api/admin/bloqueios');
      var caixa = $('#lista-folgas');
      caixa.textContent = '';
      if (!lista.length) { caixa.appendChild(el('p', 'text-muted', 'Nenhuma folga marcada.')); return; }
      lista.forEach(function (b) {
        var card = el('div', 'card mb-2');
        var corpo = el('div', 'card-body py-2 d-flex justify-content-between align-items-center gap-2');
        var info = el('div');
        var mesmoDia = b.inicio.slice(0, 10) === b.fim.slice(0, 10);
        var texto = mesmoDia
          ? dataBr(b.inicio) + ' · ' + b.inicio.slice(11) + ' às ' + b.fim.slice(11)
          : dataBr(b.inicio) + ' ' + b.inicio.slice(11) + ' até ' + dataBr(b.fim) + ' ' + b.fim.slice(11);
        info.appendChild(el('strong', '', texto));
        if (b.motivo) info.appendChild(el('div', 'small text-muted', b.motivo));
        corpo.appendChild(info);
        corpo.appendChild(botao('Remover', 'btn btn-sm btn-outline-danger', async function () {
          if (!window.confirm('Remover esta folga? Os horários voltam a ficar livres no site.')) return;
          try { await api('/api/admin/bloqueios/' + b.id, 'DELETE'); await carregarFolgas(); } catch (e) { aviso(e.message); }
        }));
        card.appendChild(corpo);
        caixa.appendChild(card);
      });
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  async function salvarFolga() {
    limparAviso();
    $('#aviso-folga').classList.add('d-none');
    var diaInteiro = $('#f-dia-inteiro').checked;
    var iniD = $('#f-ini-data').value;
    var fimD = $('#f-fim-data').value || iniD;
    if (!iniD) { aviso('Escolha o dia em que a folga começa.'); return; }
    var inicio = iniD + 'T' + (diaInteiro ? '00:00' : $('#f-ini-hora').value);
    var fim = fimD + 'T' + (diaInteiro ? '23:59' : $('#f-fim-hora').value);
    try {
      var r = await api('/api/admin/bloqueios', 'POST', { inicio: inicio, fim: fim, motivo: $('#f-motivo').value });
      $('#f-motivo').value = '';
      if (r.conflitos.length) {
        var a = $('#aviso-folga');
        a.textContent = 'Folga criada, mas estas clientes já estavam marcadas nesse período. Remarque ou avise: ' +
          r.conflitos.map(function (c) { return c.cliente + ' (' + dataBr(c.inicio) + ' ' + c.inicio.slice(11) + ')'; }).join('; ') + '.';
        a.classList.remove('d-none');
      }
      await carregarFolgas();
    } catch (e) { aviso(e.message); }
  }

  // ---------- FOTOS (reduz no navegador e envia) ----------
  // Reduzir antes de enviar deixa o envio rápido e ainda remove dados escondidos da foto (como o local onde foi tirada).
  async function enviarImagem(arquivo, maxLado) {
    if (!arquivo || !/^image\//.test(arquivo.type)) throw new Error('Escolha um arquivo de imagem (JPG, PNG ou WEBP).');
    if (arquivo.size > 25 * 1024 * 1024) throw new Error('Esse arquivo é grande demais. Escolha uma foto de até 25 MB.');
    var url = URL.createObjectURL(arquivo);
    try {
      var img = await new Promise(function (ok, erro) {
        var i = new Image();
        i.onload = function () { ok(i); };
        i.onerror = function () { erro(new Error('Não consegui abrir essa imagem. Tente uma foto JPG ou PNG.')); };
        i.src = url;
      });
      var esc = Math.min(1, maxLado / Math.max(img.naturalWidth, img.naturalHeight));
      var c = document.createElement('canvas');
      c.width = Math.max(1, Math.round(img.naturalWidth * esc));
      c.height = Math.max(1, Math.round(img.naturalHeight * esc));
      var ctx = c.getContext('2d');
      ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, c.width, c.height); // PNG transparente vira fundo branco
      ctx.drawImage(img, 0, 0, c.width, c.height);
      var blob = await new Promise(function (ok) { c.toBlob(ok, 'image/jpeg', 0.86); });
      if (!blob) throw new Error('Não consegui preparar essa imagem.');
      var r = await fetch('/api/admin/imagens', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'image/jpeg' }, body: blob });
      var dados = await r.json().catch(function () { return {}; });
      if (r.status === 401) { location.href = 'telalogin.html?next=admin.html'; throw new Error('sem login'); }
      if (!r.ok) throw new Error(dados.erro || 'Não foi possível enviar a imagem.');
      return dados.id;
    } finally { URL.revokeObjectURL(url); }
  }

  function dmy(d) { return d ? d.split('-').reverse().join('/') : ''; }

  // ---------- FÉRIAS ----------
  async function carregarFerias() {
    $('#aviso-ferias').classList.add('d-none');
    try { mostrarFerias(await api('/api/admin/site')); } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  function mostrarFerias(site) {
    var f = site.ferias;
    $('#fer-ini').value = f.inicio; $('#fer-fim').value = f.fim; $('#fer-msg').value = f.mensagem;
    var st = $('#status-ferias');
    if (!f.inicio) { st.textContent = 'Nenhuma férias cadastrada.'; return; }
    if (f.fim < estado.config.hoje) { st.textContent = 'Essas férias já passaram. Pode remover.'; return; }
    if (site.banner) {
      st.textContent = site.banner.tipo === 'agora' ? 'Você está de férias: o aviso está aparecendo no site.' : 'O aviso já está aparecendo no site.';
    } else {
      st.textContent = 'O aviso vai aparecer no site em ' + dmy(somarDias(f.inicio, -site.avisoDias)) + ' (' + site.avisoDias + ' dias antes). Os horários já ficam bloqueados.';
    }
  }

  async function enviarFerias(inicio, fim, mensagem) {
    limparAviso();
    var caixa = $('#aviso-ferias');
    caixa.classList.add('d-none');
    try {
      var r = await api('/api/admin/ferias', 'PUT', { inicio: inicio, fim: fim, mensagem: mensagem });
      mostrarFerias(r);
      if (r.conflitos.length) {
        caixa.textContent = 'Férias salvas. Mas estas clientes já estavam marcadas nesse período. Remarque ou avise: ' +
          r.conflitos.map(function (c) { return c.cliente + ' (' + dmy(c.inicio.slice(0, 10)) + ' ' + c.inicio.slice(11) + ')'; }).join('; ') + '.';
        caixa.classList.remove('d-none');
      } else {
        aviso(inicio ? 'Férias salvas. O site já bloqueou os horários desses dias.' : 'Aviso de férias removido.', 'success');
      }
    } catch (e) { aviso(e.message); }
  }

  // ---------- MEU SITE: Sobre mim ----------
  var sobre = { fotoId: null, cursos: [] };

  function previaFoto() { $('#sobre-previa').src = sobre.fotoId ? '/api/imagem/' + sobre.fotoId : 'images/kemily.jpg'; }

  function desenharCursos() {
    var caixa = $('#lista-cursos-admin');
    caixa.textContent = '';
    sobre.cursos.forEach(function (c, i) {
      var linha = el('div', 'row g-2 align-items-center mb-2');
      var cT = el('div', 'col-md-5'), cD = el('div', 'col-md-4');
      var t = el('input', 'form-control form-control-sm'); t.value = c.titulo; t.maxLength = 150; t.placeholder = 'Nome do curso'; t.setAttribute('aria-label', 'Nome do curso');
      var d = el('input', 'form-control form-control-sm'); d.value = c.detalhe; d.maxLength = 200; d.placeholder = 'Instituição · ano (opcional)'; d.setAttribute('aria-label', 'Instituição e ano');
      t.addEventListener('input', function () { c.titulo = t.value; });
      d.addEventListener('input', function () { c.detalhe = d.value; });
      cT.appendChild(t); cD.appendChild(d);
      var cB = el('div', 'col-md-3 d-flex gap-1');
      var sobe = botao('↑', 'btn btn-sm btn-outline-secondary', function () { mover(i, -1); }); sobe.title = 'Subir'; sobe.disabled = i === 0;
      var desce = botao('↓', 'btn btn-sm btn-outline-secondary', function () { mover(i, 1); }); desce.title = 'Descer'; desce.disabled = i === sobre.cursos.length - 1;
      var tira = botao('Remover', 'btn btn-sm btn-outline-danger', function () { sobre.cursos.splice(i, 1); desenharCursos(); });
      cB.appendChild(sobe); cB.appendChild(desce); cB.appendChild(tira);
      linha.appendChild(cT); linha.appendChild(cD); linha.appendChild(cB);
      caixa.appendChild(linha);
    });
    if (!sobre.cursos.length) caixa.appendChild(el('p', 'text-muted small', 'Nenhum curso cadastrado ainda.'));
  }
  function mover(i, delta) {
    var j = i + delta;
    if (j < 0 || j >= sobre.cursos.length) return;
    var x = sobre.cursos[i]; sobre.cursos[i] = sobre.cursos[j]; sobre.cursos[j] = x;
    desenharCursos();
  }

  async function carregarSite() {
    try {
      var site = await api('/api/admin/site');
      sobre.fotoId = site.sobre.foto_id;
      sobre.cursos = site.cursos.map(function (c) { return { titulo: c.titulo, detalhe: c.detalhe }; });
      $('#sobre-texto-campo').value = site.sobre.texto;
      $('#sobre-contador').textContent = String(site.sobre.texto.length);
      previaFoto();
      desenharCursos();
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  async function salvarSobre() {
    limparAviso();
    try {
      var r = await api('/api/admin/sobre', 'PUT', {
        texto: $('#sobre-texto-campo').value,
        foto_id: sobre.fotoId,
        cursos: sobre.cursos,
      });
      sobre.fotoId = r.sobre.foto_id;
      sobre.cursos = r.cursos.map(function (c) { return { titulo: c.titulo, detalhe: c.detalhe }; });
      desenharCursos();
      aviso('Sobre mim salvo. Já está no site.', 'success');
    } catch (e) { aviso(e.message); }
  }

  // ---------- SERVIÇOS ----------
  var IMAGEM_PADRAO = {
    'Massagem relaxante': 'images/massagem-relaxante.svg',
    'Massagem terapêutica': 'images/massagem-terapeutica.svg',
    'Drenagem linfática': 'images/drenagem-linfatica.svg',
  };
  function linhaServico(s) {
    var novo = !s;
    s = s || { nome: '', descricao: '', duracao_min: 50, preco_centavos: 12000, ativo: 1 };
    var card = el('div', 'painel-form mb-2');
    var linha = el('div', 'row g-2 align-items-end');
    function campo(col, rotulo, valor, tipo) {
      var c = el('div', col);
      c.appendChild(el('label', 'form-label small mb-0', rotulo));
      var i = el('input', 'form-control form-control-sm');
      i.type = tipo || 'text'; i.value = valor;
      c.appendChild(i); linha.appendChild(c);
      return i;
    }
    var nome = campo('col-md-3', 'Nome', s.nome);
    var desc = campo('col-md-3', 'Descrição', s.descricao);
    var dur = campo('col-4 col-md-1', 'Minutos', s.duracao_min, 'number');
    var preco = campo('col-4 col-md-2', 'Preço (R$)', (s.preco_centavos / 100).toFixed(2).replace('.', ','));
    var cAtivo = el('div', 'col-4 col-md-1');
    var ativo = el('input', 'form-check-input'); ativo.type = 'checkbox'; ativo.checked = !!s.ativo; ativo.id = 'ativo-' + (s.id || 'novo');
    var rot = el('label', 'form-check-label small ms-1', 'Ativo'); rot.htmlFor = ativo.id;
    cAtivo.appendChild(ativo); cAtivo.appendChild(rot); linha.appendChild(cAtivo);

    var cBtn = el('div', 'col-md-2 d-grid');
    cBtn.appendChild(botao(novo ? 'Adicionar' : 'Salvar', 'btn btn-sm btn-primary', async function () {
      var centavos = reaisParaCentavos(preco.value);
      if (Number.isNaN(centavos)) { aviso('Preço inválido.'); return; }
      var corpo = { nome: nome.value, descricao: desc.value, duracao_min: Number(dur.value), preco_centavos: centavos, ativo: ativo.checked };
      try {
        if (novo) await api('/api/admin/servicos', 'POST', corpo);
        else await api('/api/admin/servicos/' + s.id, 'PUT', corpo);
        aviso(novo ? 'Serviço adicionado.' : 'Serviço atualizado.', 'success');
        await carregarServicos();
      } catch (e) { aviso(e.message); }
    }));
    linha.appendChild(cBtn);
    card.appendChild(linha);

    // Imagem do serviço (só depois que o serviço existe)
    var imgLinha = el('div', 'd-flex flex-wrap align-items-center gap-2 mt-2');
    if (novo) {
      imgLinha.appendChild(el('span', 'small text-muted', 'Depois de adicionar o serviço, você poderá trocar a imagem dele.'));
    } else {
      var miniatura = el('img');
      miniatura.width = 56; miniatura.height = 56; miniatura.alt = 'Imagem de ' + s.nome;
      miniatura.style.cssText = 'object-fit: cover; border-radius: .5rem; border: 1px solid #e5dfcf;';
      miniatura.src = s.imagem_id ? '/api/imagem/' + s.imagem_id : (IMAGEM_PADRAO[s.nome] || 'images/servico-generico.svg');
      var arquivo = el('input'); arquivo.type = 'file'; arquivo.accept = 'image/*'; arquivo.className = 'd-none';
      arquivo.addEventListener('change', async function () {
        if (!arquivo.files.length) return;
        limparAviso();
        try {
          var id = await enviarImagem(arquivo.files[0], 1000);
          await api('/api/admin/servicos/' + s.id + '/imagem', 'PUT', { imagem_id: id });
          aviso('Imagem de "' + s.nome + '" atualizada.', 'success');
          await carregarServicos();
        } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
      });
      imgLinha.appendChild(miniatura);
      imgLinha.appendChild(botao('Trocar imagem', 'btn btn-sm btn-outline-verde', function () { arquivo.click(); }));
      if (s.imagem_id) {
        imgLinha.appendChild(botao('Voltar à imagem original', 'btn btn-sm btn-outline-secondary', async function () {
          try {
            await api('/api/admin/servicos/' + s.id + '/imagem', 'PUT', { imagem_id: null });
            aviso('Imagem original de "' + s.nome + '" restaurada.', 'success');
            await carregarServicos();
          } catch (e) { aviso(e.message); }
        }));
      }
      imgLinha.appendChild(arquivo);
    }
    card.appendChild(imgLinha);
    return card;
  }

  async function carregarServicos() {
    try {
      estado.servicos = await api('/api/admin/servicos');
      var caixa = $('#lista-servicos');
      caixa.textContent = '';
      estado.servicos.forEach(function (s) { caixa.appendChild(linhaServico(s)); });
      var nv = $('#novo-servico'); nv.textContent = ''; nv.appendChild(linhaServico(null));
      preencherSelectServicos();
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  function preencherSelectServicos() {
    var sel = $('#n-servico');
    sel.textContent = '';
    estado.servicos.filter(function (s) { return s.ativo; }).forEach(function (s) {
      var o = el('option', '', s.nome + ' (' + s.duracao_min + ' min · ' + brl(s.preco_centavos) + ')');
      o.value = s.id; sel.appendChild(o);
    });
  }

  // ---------- início ----------
  async function iniciar() {
    try {
      var eu = await api('/api/eu');
      if (!eu.usuario) { location.href = 'telalogin.html?next=admin.html'; return; }
      if (eu.usuario.papel !== 'admin') { $('#restrito').classList.remove('d-none'); return; }
      $('#conteudo').classList.remove('d-none');

      estado.config = await api('/api/config');
      var hoje = estado.config.hoje;
      $('#de').value = hoje;
      $('#ate').value = somarDias(hoje, 14);
      $('#n-data').value = hoje;
      $('#n-hora').value = estado.config.abre;
      $('#f-ini-data').value = hoje;
      preencherMeses();

      estado.servicos = await api('/api/admin/servicos');
      preencherSelectServicos();
      await carregarAgenda();
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  document.querySelectorAll('.aba').forEach(function (b) { b.addEventListener('click', function () { abrirAba(b.dataset.aba); }); });
  $('#atualizar').addEventListener('click', carregarAgenda);
  $('#novo').addEventListener('click', function () { $('#form-novo').classList.toggle('d-none'); });
  $('#cancelar-novo').addEventListener('click', function () { $('#form-novo').classList.add('d-none'); });
  $('#salvar-novo').addEventListener('click', salvarNovo);
  document.querySelectorAll('input[name=tipo-cliente]').forEach(function (r) { r.addEventListener('change', selecionarTipoCliente); });
  $('#busca-cliente').addEventListener('input', function () { clearTimeout(temporizadorBusca); temporizadorBusca = setTimeout(buscarClientes, 250); });
  $('#mes').addEventListener('change', carregarGanhos);
  $('#busca-clientes').addEventListener('input', function () { clearTimeout(temporizadorClientes); temporizadorClientes = setTimeout(carregarClientes, 250); });
  $('#salvar-conta').addEventListener('click', async function () {
    if ($('#c-nova').value !== $('#c-confirmar').value) { aviso('As senhas novas não são iguais.'); return; }
    try {
      await api('/api/senha', 'POST', { atual: $('#c-atual').value, nova: $('#c-nova').value });
      $('#c-atual').value = ''; $('#c-nova').value = ''; $('#c-confirmar').value = '';
      aviso('Senha alterada com sucesso.', 'success');
    } catch (e) { aviso(e.message); }
  });
  $('#salvar-folga').addEventListener('click', salvarFolga);
  $('#salvar-horarios').addEventListener('click', salvarHorarios);
  $('#salvar-ferias').addEventListener('click', function () { enviarFerias($('#fer-ini').value, $('#fer-fim').value, $('#fer-msg').value); });
  $('#remover-ferias').addEventListener('click', function () {
    if (window.confirm('Remover o aviso de férias e voltar a oferecer horários nesses dias?')) enviarFerias('', '', '');
  });
  $('#sobre-trocar-foto').addEventListener('click', function () { $('#sobre-arquivo').click(); });
  $('#sobre-arquivo').addEventListener('change', async function (ev) {
    var f = ev.target.files[0];
    ev.target.value = '';
    if (!f) return;
    limparAviso();
    try {
      sobre.fotoId = await enviarImagem(f, 900);
      previaFoto();
      aviso('Foto enviada. Clique em "Salvar Sobre mim" para publicar no site.', 'info');
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  });
  $('#sobre-foto-padrao').addEventListener('click', function () { sobre.fotoId = null; previaFoto(); });
  $('#sobre-texto-campo').addEventListener('input', function () { $('#sobre-contador').textContent = String($('#sobre-texto-campo').value.length); });
  $('#add-curso').addEventListener('click', function () {
    if (sobre.cursos.length >= 30) { aviso('Máximo de 30 cursos.', 'warning'); return; }
    sobre.cursos.push({ titulo: '', detalhe: '' }); desenharCursos();
  });
  $('#salvar-sobre').addEventListener('click', salvarSobre);
  $('#copiar-horario').addEventListener('click', copiarHorario);
  $('#sair').addEventListener('click', async function () {
    await fetch('/api/logout', { method: 'POST', credentials: 'same-origin' });
    location.href = 'index.html';
  });
  iniciar();
})();
