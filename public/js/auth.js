// Liga os formulários de cadastro e login ao backend.
(function () {
  var aviso = document.getElementById('aviso');

  function mostrarErro(msg) {
    aviso.textContent = msg;
    aviso.classList.remove('d-none');
  }

  function destino(usuario) {
    var params = new URLSearchParams(location.search);
    var next = params.get('next');
    // só aceita voltar para páginas do próprio site
    if (next && /^[a-z0-9_-]+\.html$/i.test(next)) return next;
    return usuario.papel === 'admin' ? 'admin.html' : 'agendar.html';
  }

  async function enviar(url, corpo, botao) {
    aviso.classList.add('d-none');
    botao.disabled = true;
    try {
      var r = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(corpo),
      });
      var dados = await r.json().catch(function () { return {}; });
      if (!r.ok) { mostrarErro(dados.erro || 'Algo deu errado. Tente novamente.'); return; }
      location.href = destino(dados.usuario);
    } catch (e) {
      mostrarErro('Não foi possível conectar ao servidor.');
    } finally {
      botao.disabled = false;
    }
  }

  // Quem já está logada não precisa ver login/cadastro de novo
  fetch('/api/eu', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) { if (d.usuario) location.replace(destino(d.usuario)); })
    .catch(function () {});

  // Número do WhatsApp no "esqueci a senha" (vem da configuração do sistema)
  var linkWhats = document.getElementById('link-whats');
  if (linkWhats) {
    fetch('/api/config').then(function (r) { return r.json(); }).then(function (c) {
      linkWhats.href = 'https://wa.me/' + c.whatsapp + '?text=' + encodeURIComponent('Olá, Kemily! Esqueci a senha do site e preciso de uma nova.');
    }).catch(function () {});
  }

  var formCadastro = document.getElementById('form-cadastro');
  if (formCadastro) {
    formCadastro.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var v = function (id) { return document.getElementById(id).value; };
      if (v('senha') !== v('confirmarSenha')) { mostrarErro('As senhas não são iguais.'); return; }
      enviar('/api/cadastro', {
        nome: v('nome'), email: v('email'), telefone: v('telefone'), senha: v('senha'),
      }, formCadastro.querySelector('button[type=submit]'));
    });
  }

  var formLogin = document.getElementById('form-login');
  if (formLogin) {
    formLogin.addEventListener('submit', function (ev) {
      ev.preventDefault();
      enviar('/api/login', {
        email: document.getElementById('floatingInput').value,
        senha: document.getElementById('floatingPassword').value,
        lembrar: document.getElementById('rememberPasswordCheck').checked,
      }, formLogin.querySelector('button[type=submit]'));
    });
  }
})();
