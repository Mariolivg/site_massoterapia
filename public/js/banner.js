// Aviso de férias no topo da página (a Kemily liga e desliga no painel, aba "Horários").
// Se a API não responder, simplesmente não aparece nada.
(function () {
  function dmy(d) { return d.split('-').reverse().join('/'); }
  fetch('/api/site', { credentials: 'same-origin' })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (s) {
      var b = s && s.banner;
      if (!b) return;
      var caixa = document.createElement('div');
      caixa.className = 'banner-aviso banner-' + b.tipo;
      caixa.setAttribute('role', 'status');
      var icone = document.createElement('i');
      icone.className = 'bi bi-brightness-high me-2';
      icone.setAttribute('aria-hidden', 'true');
      var texto = document.createElement('span');
      texto.textContent = b.tipo === 'agora'
        ? 'A Kemily está de férias até ' + dmy(b.fim) + ' e volta a atender em ' + dmy(b.volta) + '.'
        : 'Aviso: a Kemily estará de férias de ' + dmy(b.inicio) + ' a ' + dmy(b.fim) + '. Agende antes dessa data ou a partir de ' + dmy(b.volta) + '.';
      caixa.appendChild(icone);
      caixa.appendChild(texto);
      if (b.mensagem) {
        var extra = document.createElement('span');
        extra.className = 'banner-extra';
        extra.textContent = ' ' + b.mensagem;
        caixa.appendChild(extra);
      }
      document.body.insertBefore(caixa, document.body.firstChild);
    })
    .catch(function () {});
})();
