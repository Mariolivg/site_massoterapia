(function () {
  var $ = function (s) { return document.querySelector(s); };
  var estado = { config: null, servicos: [], servicoId: null, hora: null, remarcando: null };
  var NOMES_DIAS = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];

  // "segunda, terça e sexta" a partir dos dias em que a Kemily atende (ela ajusta isso no painel)
  function diasEmTexto(dias) {
    var nomes = dias.slice().sort(function (a, b) { return ((a + 6) % 7) - ((b + 6) % 7); }) // semana começando na segunda
      .map(function (d) { return NOMES_DIAS[d]; });
    if (nomes.length <= 1) return nomes.join('');
    return nomes.slice(0, -1).join(', ') + ' e ' + nomes[nomes.length - 1];
  }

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

  async function api(url, metodo, corpo) {
    var init = { method: metodo || 'GET', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' } };
    if (corpo !== undefined) init.body = JSON.stringify(corpo);
    var r = await fetch(url, init);
    var dados = await r.json().catch(function () { return {}; });
    if (r.status === 401) { location.href = 'telalogin.html?next=agendar.html'; throw new Error('sem login'); }
    if (!r.ok) throw new Error(dados.erro || 'Algo deu errado. Tente novamente.');
    return dados;
  }

  // ---------- serviços ----------
  function desenharServicos() {
    var lista = $('#lista-servicos');
    lista.textContent = '';
    estado.servicos.forEach(function (s) {
      var col = el('div', 'col-md-4');
      var card = el('div', 'card servico-opcao h-100' + (s.id === estado.servicoId ? ' selecionado' : ''));
      var corpo = el('div', 'card-body');
      corpo.appendChild(el('h4', 'h6 mb-1', s.nome));
      corpo.appendChild(el('p', 'small text-muted mb-2', s.descricao));
      corpo.appendChild(el('p', 'small mb-0', s.duracao_min + ' min · ' + brl(s.preco_centavos)));
      card.appendChild(corpo);
      card.addEventListener('click', function () {
        if (estado.remarcando) return;
        limparAviso();
        estado.servicoId = s.id;
        estado.hora = null;
        desenharServicos();
        $('#data').disabled = false;
        carregarHorarios();
      });
      col.appendChild(card);
      lista.appendChild(col);
    });
  }

  // ---------- horários ----------
  function atualizarConfirmar() {
    $('#confirmar').disabled = !(estado.hora && $('#data').value);
  }

  async function carregarHorarios() {
    var data = $('#data').value;
    var caixa = $('#horarios');
    estado.hora = null;
    atualizarConfirmar();
    if (!data || (!estado.servicoId && !estado.remarcando)) {
      caixa.textContent = '';
      caixa.appendChild(el('span', 'text-muted', 'Escolha o serviço e o dia para ver os horários.'));
      return;
    }
    var url = '/api/horarios?data=' + encodeURIComponent(data) +
      (estado.remarcando ? '&agendamento_id=' + estado.remarcando.id : '&servico_id=' + estado.servicoId);
    try {
      var r = await api(url);
      caixa.textContent = '';
      if (!r.horarios.length) {
        caixa.appendChild(el('span', 'text-muted', 'Sem horários livres neste dia. Tente outra data.'));
        return;
      }
      r.horarios.forEach(function (h) {
        var b = el('button', 'btn btn-outline-verde horario-btn', h);
        b.type = 'button';
        b.addEventListener('click', function () {
          estado.hora = h;
          caixa.querySelectorAll('.horario-btn').forEach(function (x) { x.classList.remove('selecionado'); });
          b.classList.add('selecionado');
          atualizarConfirmar();
        });
        caixa.appendChild(b);
      });
    } catch (e) { aviso(e.message); }
  }

  function validarDia() {
    limparAviso();
    var v = $('#data').value;
    if (!v) return;
    var d = v.split('-').map(Number);
    var dow = new Date(d[0], d[1] - 1, d[2]).getDay();
    if (estado.config.diasAtendimento.indexOf(dow) === -1) {
      $('#dica-data').textContent = estado.config.diasAtendimento.length
        ? 'A Kemily não atende neste dia. Ela atende: ' + diasEmTexto(estado.config.diasAtendimento) + '.'
        : 'No momento não há dias de atendimento disponíveis. Fale com a Kemily pelo WhatsApp.';
      $('#data').value = '';
      carregarHorarios();
      return;
    }
    $('#dica-data').textContent = '';
    carregarHorarios();
  }

  // ---------- confirmar ----------
  async function confirmar() {
    var inicio = $('#data').value + 'T' + estado.hora;
    $('#confirmar').disabled = true;
    try {
      if (estado.remarcando) {
        await api('/api/agendamentos/' + estado.remarcando.id + '/remarcar', 'POST', { inicio: inicio });
        location.href = 'perfil.html?remarcado=' + encodeURIComponent(inicio); // o perfil mostra a sessão e a confirmação
      } else {
        await api('/api/agendamentos', 'POST', { servico_id: estado.servicoId, inicio: inicio });
        location.href = 'perfil.html?agendado=' + encodeURIComponent(inicio);
      }
    } catch (e) {
      aviso(e.message);
      await carregarHorarios(); // atualiza a lista caso o horário tenha sido tomado
    }
  }

  function entrarNaRemarcacao(ag) {
    estado.remarcando = ag;
    estado.hora = null;
    $('#titulo-agendar').textContent = 'Remarcar sessão';
    var p = partes(ag.inicio);
    $('#texto-remarcando').textContent = 'Remarcando ' + ag.servico + ' de ' + p.dia + ' às ' + p.hora + '. Escolha o novo dia e horário.';
    $('#faixa-remarcando').classList.remove('d-none');
    $('#passo-servico').classList.add('d-none');
    $('#confirmar').textContent = 'Confirmar nova data';
    $('#data').disabled = false;
    $('#data').value = '';
    carregarHorarios();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  // ---------- início ----------
  async function iniciar() {
    try {
      var eu = await api('/api/eu');
      if (!eu.usuario) { location.href = 'telalogin.html?next=agendar.html'; return; }
      $('#saudacao').textContent = 'Olá, ' + eu.usuario.nome.split(' ')[0] + '!';

      estado.config = await api('/api/config');
      var c = estado.config;
      var campo = $('#data');
      campo.min = c.hoje;
      var max = new Date(c.hoje + 'T00:00:00'); max.setDate(max.getDate() + c.janelaDias);
      campo.max = max.getFullYear() + '-' + String(max.getMonth() + 1).padStart(2, '0') + '-' + String(max.getDate()).padStart(2, '0');
      $('#whatsapp').href = 'https://wa.me/' + c.whatsapp;

      // Vindo do perfil pelo botão "Remarcar": ?remarcar=ID
      var idRemarcar = new URLSearchParams(location.search).get('remarcar');
      if (idRemarcar && /^\d+$/.test(idRemarcar)) {
        var minhas = await api('/api/agendamentos/meus');
        var ag = minhas.filter(function (a) { return String(a.id) === idRemarcar; })[0];
        if (ag && ag.pode_alterar) { entrarNaRemarcacao(ag); return; }
        aviso('Essa sessão não pode ser remarcada pelo site. Se precisar, fale com a Kemily pelo WhatsApp.', 'warning');
      }

      estado.servicos = await api('/api/servicos');
      desenharServicos();
    } catch (e) { if (e.message !== 'sem login') aviso(e.message); }
  }

  $('#data').addEventListener('change', validarDia);
  $('#confirmar').addEventListener('click', confirmar);
  $('#sair').addEventListener('click', async function () {
    await fetch('/api/logout', { method: 'POST', credentials: 'same-origin' });
    location.href = 'index.html';
  });
  iniciar();
})();
