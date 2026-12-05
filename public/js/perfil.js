// Página "Meu perfil": próximas sessões, histórico, dados da cliente e informações importantes.
(function () {
  var $ = function (s) { return document.querySelector(s); };
  var estado = { config: null, perfil: null, sessoes: [] };

  // ---------- utilidades ----------
  function el(tag, classe, texto) {
    var e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto !== undefined) e.textContent = texto;
    return e;
  }
  function brl(centavos) {
    return (centavos / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  }
  function partes(inicio) { // "2026-11-09T09:00"
    var d = inicio.slice(0, 10).split('-').map(Number);
    var data = new Date(d[0], d[1] - 1, d[2]);
    return {
      dia: data.toLocaleDateString('pt-BR', { weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' }),
      hora: inicio.slice(11),
    };
  }
  function aviso(msg, tipo) {
    var a = $('#aviso');
    a.textContent = msg;
    a.className = 'alert alert-' + (tipo || 'danger');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
  function limparAviso() { $('#aviso').className = 'alert d-none'; }
  function fmtTel(tel) { // 51999998888 -> (51) 99999-8888
    if (tel && tel.length === 11) return '(' + tel.slice(0, 2) + ') ' + tel.slice(2, 7) + '-' + tel.slice(7);
    if (tel && tel.length === 10) return '(' + tel.slice(0, 2) + ') ' + tel.slice(2, 6) + '-' + tel.slice(6);
    return tel || '';
  }

  async function api(url, metodo, corpo) {
    var init = { method: metodo || 'GET', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' } };
    if (corpo !== undefined) init.body = JSON.stringify(corpo);
    var r = await fetch(url, init);
    var dados = await r.json().catch(function () { return {}; });
    if (r.status === 401) { location.href = 'telalogin.html?next=perfil.html'; throw new Error('sem login'); }
    if (!r.ok) throw new Error(dados.erro || 'Algo deu errado. Tente novamente.');
    return dados;
  }

  // ---------- sessões ----------
  var ROTULO = {
    agendado: ['Agendada', 'text-bg-success'],
    concluido: ['Compareceu', 'text-bg-secondary'],
    cancelado: ['Cancelada', 'text-bg-light border'],
    aguardando: ['Aguardando confirmação', 'text-bg-warning'],
  };

  function cartaoSessao(ag, tipo) {
    var p = partes(ag.inicio);
    var card = el('div', 'card mb-2 sessao' + (tipo === 'feita' ? ' feita' : '') + (tipo === 'cancelada' ? ' cancelada' : '') + (tipo === 'aguardando' ? ' aguardando' : ''));
    var corpo = el('div', 'card-body d-flex flex-wrap justify-content-between align-items-center gap-2');
    var info = el('div');
    info.appendChild(el('strong', '', ag.servico));
    info.appendChild(el('div', 'small', p.dia.charAt(0).toUpperCase() + p.dia.slice(1) + ' às ' + p.hora + ' · ' + ag.duracao_min + ' min · ' + brl(ag.preco_centavos)));

    var direita = el('div', 'd-flex flex-wrap align-items-center gap-2');
    var rot = ROTULO[tipo === 'proxima' ? 'agendado' : tipo === 'feita' ? 'concluido' : tipo === 'cancelada' ? 'cancelado' : 'aguardando'];
    direita.appendChild(el('span', 'badge ' + rot[1], rot[0]));

    if (tipo === 'proxima') {
      if (ag.pode_alterar) {
        var bR = el('a', 'btn btn-sm btn-outline-verde', 'Remarcar');
        bR.href = 'agendar.html?remarcar=' + encodeURIComponent(ag.id);
        var bC = el('button', 'btn btn-sm btn-outline-danger', 'Cancelar'); bC.type = 'button';
        bC.addEventListener('click', async function () {
          if (!window.confirm('Cancelar a sessão de ' + p.dia + ' às ' + p.hora + '?')) return;
          try {
            await api('/api/agendamentos/' + ag.id + '/cancelar', 'POST', {});
            await carregarSessoes();
            aviso('Sessão cancelada.', 'success');
          } catch (e) { aviso(e.message); }
        });
        direita.appendChild(bR); direita.appendChild(bC);
      } else {
        var alterar = el('a', 'small', 'Para alterar, fale pelo WhatsApp');
        alterar.href = 'https://wa.me/' + estado.config.whatsapp + '?text=' + encodeURIComponent(
          'Olá, Kemily! Preciso alterar minha sessão de ' + ag.servico + ' de ' + p.dia + ' às ' + p.hora + '.');
        alterar.target = '_blank'; alterar.rel = 'noopener';
        direita.appendChild(alterar);
      }
    }
    corpo.appendChild(info); corpo.appendChild(direita);
    card.appendChild(corpo);
    return card;
  }

  function vazio(texto) { return el('p', 'text-muted', texto); }

  async function carregarSessoes() {
    var lista = await api('/api/agendamentos/meus'); // vem da mais nova para a mais antiga
    var agora = estado.config.agora;
    estado.sessoes = lista;

    var proximas = lista.filter(function (a) { return a.status === 'agendado' && a.inicio >= agora; })
      .sort(function (a, b) { return a.inicio < b.inicio ? -1 : 1; });
    var aguardando = lista.filter(function (a) { return a.status === 'agendado' && a.inicio < agora; });
    var feitas = lista.filter(function (a) { return a.status === 'concluido'; });
    var canceladas = lista.filter(function (a) { return a.status === 'cancelado'; });

    var cx = $('#proximas');
    cx.textContent = '';
    if (!proximas.length) {
      var v = vazio('Você não tem sessões marcadas no momento. ');
      var l = el('a', '', 'Agendar agora'); l.href = 'agendar.html';
      v.appendChild(l);
      cx.appendChild(v);
    }
    proximas.forEach(function (a) { cx.appendChild(cartaoSessao(a, 'proxima')); });

    // resumo
    var resumo = $('#resumo');
    resumo.textContent = '';
    function caixa(valor, rotulo) {
      var col = el('div', 'col-6 col-md-4');
      var b = el('div', 'resumo');
      b.appendChild(el('div', 'valor', valor));
      b.appendChild(el('div', 'rotulo', rotulo));
      col.appendChild(b);
      resumo.appendChild(col);
    }
    caixa(String(feitas.length), feitas.length === 1 ? 'sessão realizada' : 'sessões realizadas');
    caixa(feitas.length ? partes(feitas[0].inicio).dia.split(', ').slice(1).join(', ') : '—', 'última sessão');
    caixa(String(proximas.length), proximas.length === 1 ? 'sessão agendada' : 'sessões agendadas');

    // histórico: as realizadas e as que já passaram e aguardam a Kemily confirmar
    var h = $('#historico');
    h.textContent = '';
    var passadas = aguardando.map(function (a) { return { ag: a, tipo: 'aguardando' }; })
      .concat(feitas.map(function (a) { return { ag: a, tipo: 'feita' }; }))
      .sort(function (a, b) { return a.ag.inicio < b.ag.inicio ? 1 : -1; });
    if (!passadas.length) h.appendChild(vazio('Quando você fizer sua primeira sessão, ela aparecerá aqui.'));
    passadas.forEach(function (x) { h.appendChild(cartaoSessao(x.ag, x.tipo)); });

    var bloco = $('#bloco-canceladas');
    bloco.classList.toggle('d-none', !canceladas.length);
    $('#resumo-canceladas').textContent = canceladas.length + (canceladas.length === 1 ? ' sessão cancelada' : ' sessões canceladas');
    var cc = $('#canceladas');
    cc.textContent = '';
    canceladas.forEach(function (a) { cc.appendChild(cartaoSessao(a, 'cancelada')); });
  }

  // ---------- dados ----------
  function preencherFormulario(p) {
    $('#p-nome').value = p.nome;
    $('#p-email').value = p.email;
    $('#p-telefone').value = fmtTel(p.telefone);
    $('#p-observacoes').value = p.observacoes;
    $('#p-senha-email').value = '';
    atualizarContador();
    atualizarCampoSenhaEmail();
  }
  function atualizarContador() { $('#contador').textContent = String($('#p-observacoes').value.length); }
  function atualizarCampoSenhaEmail() {
    var mudou = estado.perfil && $('#p-email').value.trim().toLowerCase() !== estado.perfil.email;
    $('#bloco-senha-email').classList.toggle('d-none', !mudou);
  }

  async function salvarPerfil(ev) {
    ev.preventDefault();
    limparAviso();
    $('#salvo').classList.add('d-none');
    var botao = $('#salvar-perfil');
    botao.disabled = true;
    try {
      var r = await api('/api/perfil', 'PUT', {
        nome: $('#p-nome').value,
        email: $('#p-email').value,
        telefone: $('#p-telefone').value,
        observacoes: $('#p-observacoes').value,
        senha_atual: $('#p-senha-email').value,
      });
      estado.perfil = r.perfil;
      preencherFormulario(r.perfil);
      $('#saudacao').textContent = 'Olá, ' + r.perfil.nome.split(' ')[0] + '!';
      $('#salvo').classList.remove('d-none');
      setTimeout(function () { $('#salvo').classList.add('d-none'); }, 4000);
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
    finally { botao.disabled = false; }
  }

  // ---------- início ----------
  async function iniciar() {
    try {
      var eu = await api('/api/eu');
      if (!eu.usuario) { location.href = 'telalogin.html?next=perfil.html'; return; }
      estado.config = await api('/api/config');
      $('#whatsapp').href = 'https://wa.me/' + estado.config.whatsapp;
      $('#regra-cancelamento').textContent = 'Você pode remarcar ou cancelar pelo site com pelo menos ' + estado.config.antecedenciaCancelarHoras + 'h de antecedência.';

      var r = await api('/api/perfil');
      estado.perfil = r.perfil;
      $('#saudacao').textContent = 'Olá, ' + r.perfil.nome.split(' ')[0] + '!';
      preencherFormulario(r.perfil);
      await carregarSessoes();

      // Mensagem depois de agendar ou remarcar (a página de agendar redireciona para cá)
      var params = new URLSearchParams(location.search);
      var formato = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/;
      var novo = params.get('agendado'), remarcado = params.get('remarcado');
      if (novo && formato.test(novo)) {
        var p = partes(novo);
        aviso('Agendado! Te esperamos em ' + p.dia + ' às ' + p.hora + '.', 'success');
      } else if (remarcado && formato.test(remarcado)) {
        var q = partes(remarcado);
        aviso('Sessão remarcada para ' + q.dia + ' às ' + q.hora + '.', 'success');
      }
      if (novo || remarcado) history.replaceState(null, '', 'perfil.html');
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  $('#form-perfil').addEventListener('submit', salvarPerfil);
  $('#p-observacoes').addEventListener('input', atualizarContador);
  $('#p-email').addEventListener('input', atualizarCampoSenhaEmail);
  $('#salvar-senha').addEventListener('click', async function () {
    limparAviso();
    var atual = $('#senha-atual').value, nova = $('#senha-nova').value;
    if (nova !== $('#senha-confirmar').value) { aviso('As senhas novas não são iguais.'); return; }
    try {
      await api('/api/senha', 'POST', { atual: atual, nova: nova });
      $('#senha-atual').value = ''; $('#senha-nova').value = ''; $('#senha-confirmar').value = '';
      $('#conta').open = false;
      aviso('Senha alterada com sucesso.', 'success');
    } catch (e) { aviso(e.message); }
  });
  $('#sair').addEventListener('click', async function () {
    await fetch('/api/logout', { method: 'POST', credentials: 'same-origin' });
    location.href = 'index.html';
  });
  iniciar();
})();
