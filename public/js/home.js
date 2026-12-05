// Página inicial: deixa preços, serviços, WhatsApp e menu sempre iguais ao que está no sistema.
// Se algo falhar (ex.: servidor fora do ar), a página continua funcionando com o texto que já está no HTML.
(function () {
  function brl(c) { return (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }); }
  function el(tag, classe, texto) {
    var e = document.createElement(tag);
    if (classe) e.className = classe;
    if (texto !== undefined) e.textContent = texto;
    return e;
  }
  function getJson(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error(String(r.status));
      return r.json();
    });
  }
  function fmtTelefone(numero) { // 5551900000000 -> (51) 9 0000-0000
    var d = String(numero).replace(/\D/g, '');
    if (d.indexOf('55') === 0) d = d.slice(2);
    if (d.length === 11) return '(' + d.slice(0, 2) + ') ' + d.charAt(2) + ' ' + d.slice(3, 7) + '-' + d.slice(7);
    if (d.length === 10) return '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6);
    return numero;
  }

  // ---------- WhatsApp ----------
  getJson('/api/config').then(function (c) {
    document.querySelectorAll('[data-whatsapp]').forEach(function (a) {
      var msg = a.getAttribute('data-mensagem');
      a.href = 'https://wa.me/' + c.whatsapp + (msg ? '?text=' + encodeURIComponent(msg) : '');
    });
    document.querySelectorAll('[data-whatsapp-numero]').forEach(function (a) {
      a.textContent = fmtTelefone(c.whatsapp);
    });
    // Endereço e mapa seguem o endereço do sistema (ENDERECO no .env), se for diferente do que está no HTML
    if (c.endereco) {
      var q = encodeURIComponent(c.endereco);
      document.querySelectorAll('[data-endereco]').forEach(function (e) { e.textContent = c.endereco; });
      var mapa = document.getElementById('mapa');
      if (mapa) mapa.src = 'https://www.google.com/maps?q=' + q + '&output=embed';
      var g = document.querySelector('[data-mapa-google]');
      if (g) g.href = 'https://www.google.com/maps/search/?api=1&query=' + q;
      var w = document.querySelector('[data-mapa-waze]');
      if (w) w.href = 'https://waze.com/ul?q=' + q + '&navigate=yes';
    }
  }).catch(function () {});

  // ---------- Serviços ----------
  function textoPreco(s) { return 'Duração: ' + s.duracao_min + ' min \u00b7 ' + brl(s.preco_centavos); }

  function criarCard(s) {
    var card = el('div', 'servico-card fade-in-up is-visible');
    card.setAttribute('data-servico', s.nome);
    var imgBox = el('div', 'servico-imagem-wrapper');
    imgBox.appendChild(el('span', 'servico-numero', ''));
    var img = el('img');
    img.src = s.imagem_id ? '/api/imagem/' + s.imagem_id : 'images/servico-generico.svg';
    img.alt = s.nome;
    imgBox.appendChild(img);
    var corpo = el('div', 'servico-conteudo');
    corpo.appendChild(el('h5', 'servico-titulo', s.nome));
    corpo.appendChild(el('p', 'servico-texto', s.descricao));
    corpo.appendChild(el('p', 'servico-preco', textoPreco(s)));
    var a = el('a', 'btn btn-outline-verde', 'Agendar');
    a.href = 'agendar.html';
    corpo.appendChild(a);
    card.appendChild(imgBox);
    card.appendChild(corpo);
    return card;
  }

  getJson('/api/servicos').then(function (lista) {
    if (!Array.isArray(lista) || !lista.length) return;
    var grade = document.getElementById('servicos-grid');
    var porNome = {};
    lista.forEach(function (s) { porNome[s.nome] = s; });

    // Cards que já existem: atualiza preço/duração, esconde os desativados
    grade.querySelectorAll('.servico-card[data-servico]').forEach(function (card) {
      var s = porNome[card.getAttribute('data-servico')];
      if (!s) { card.remove(); return; }
      var preco = card.querySelector('.servico-preco');
      if (preco) preco.textContent = textoPreco(s);
      // Foto trocada no painel
      var foto = card.querySelector('.servico-imagem-wrapper img');
      if (foto && s.imagem_id) foto.src = '/api/imagem/' + s.imagem_id;
      delete porNome[s.nome];
    });
    // Serviços novos criados no painel da Kemily ganham um card
    lista.forEach(function (s) { if (porNome[s.nome]) grade.appendChild(criarCard(s)); });
    // Numeração 01, 02, 03...
    grade.querySelectorAll('.servico-numero').forEach(function (n, i) {
      n.textContent = String(i + 1).padStart(2, '0');
    });
  }).catch(function () {});

  // ---------- Sobre mim (texto, foto e cursos editados no painel) ----------
  getJson('/api/site').then(function (site) {
    var texto = site.sobre && site.sobre.texto;
    var caixa = document.getElementById('sobre-texto');
    if (texto && caixa) { // vazio = continua o texto que já está no HTML
      caixa.textContent = '';
      texto.split(/\n\s*\n/).forEach(function (par) {
        if (par.trim()) caixa.appendChild(el('p', '', par.trim()));
      });
    }
    var foto = document.getElementById('sobre-foto');
    if (foto && site.sobre && site.sobre.foto_id) foto.src = '/api/imagem/' + site.sobre.foto_id;

    var lista = document.getElementById('lista-cursos');
    if (lista && Array.isArray(site.cursos) && site.cursos.length) {
      lista.textContent = '';
      site.cursos.forEach(function (c) {
        var li = el('li', '', c.titulo);
        if (c.detalhe) li.appendChild(el('span', 'curso-detalhe', c.detalhe));
        lista.appendChild(li);
      });
      document.getElementById('sobre-cursos').classList.remove('d-none');
    }
  }).catch(function () {});

  // ---------- Menu: visitante x pessoa logada ----------
  getJson('/api/eu').then(function (r) {
    if (!r.usuario) return;
    document.querySelectorAll('[data-visitante]').forEach(function (e) { e.classList.add('d-none'); });
    document.querySelectorAll('[data-logada]').forEach(function (e) { e.classList.remove('d-none'); });
    if (r.usuario.papel === 'admin') {
      var link = document.getElementById('nav-minha-area');
      link.textContent = 'Painel';
      link.href = 'admin.html';
    }
  }).catch(function () {});

  var sair = document.getElementById('nav-sair');
  if (sair) {
    sair.addEventListener('click', function () {
      fetch('/api/logout', { method: 'POST', credentials: 'same-origin' }).finally(function () { location.reload(); });
    });
  }
})();
