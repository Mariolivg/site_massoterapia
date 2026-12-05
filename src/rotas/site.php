<?php
// "Sobre mim", fotos, cursos e aviso de férias: parte pública e parte do painel da Kemily.
declare(strict_types=1);

// ---------- Público ----------
function rota_site(array $m): void
{
    Http::json(200, [
        'sobre' => ['texto' => Site::obter('sobre_texto'), 'foto_id' => Site::fotoSobreId()],
        'cursos' => Site::cursos(),
        'banner' => Site::banner(),
    ]);
}

function rota_imagem(array $m): void
{
    $id = (int) $m[1];
    $img = DB::linha('SELECT mime, dados FROM imagens WHERE id = ?', [$id]);
    if (!$img) {
        Http::erro(404, 'Imagem não encontrada.');
    }
    $etag = '"img-' . $id . '"'; // cada envio gera um número novo, então a imagem de um número nunca muda
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . $img['mime']);
    header('Content-Length: ' . strlen($img['dados']));
    echo $img['dados'];
    exit;
}

// ---------- Painel: imagens ----------
function rota_admin_enviar_imagem(array $m): void
{
    Auth::exigirAdmin();
    // Só aceita o corpo como imagem (um formulário de outro site não consegue enviar assim)
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'image/')) {
        Http::erro(415, 'Envie uma imagem JPG, PNG ou WEBP.');
    }
    $bin = (string) stream_get_contents(fopen('php://input', 'rb'), Imagem::MAX_BYTES + 1);
    [$mime, $erro] = Imagem::validar($bin);
    if ($erro !== null) {
        Http::erro(strlen($bin) > Imagem::MAX_BYTES ? 413 : 400, $erro);
    }
    Http::json(201, ['id' => Imagem::guardar($bin, $mime)]);
}

function rota_admin_servico_imagem(array $m): void
{
    Auth::exigirAdmin();
    $id = (int) $m[1];
    if (!DB::linha('SELECT 1 FROM servicos WHERE id = ?', [$id])) {
        Http::erro(404, 'Serviço não encontrado.');
    }
    $b = Http::corpo();
    $imagem = $b['imagem_id'] ?? null;
    if ($imagem !== null) {
        $imagem = Http::inteiro($imagem);
        if ($imagem === null || !Imagem::existe($imagem)) {
            Http::erro(400, 'Imagem inválida. Envie a foto de novo.');
        }
    }
    DB::exec('UPDATE servicos SET imagem_id = ? WHERE id = ?', [$imagem, $id]);
    Imagem::limparOrfas();
    Http::json(200, ['imagem_id' => $imagem]);
}

// ---------- Painel: Sobre mim, cursos e férias ----------
function admin_site_dados(): array
{
    return [
        'sobre' => [
            'texto' => Site::obter('sobre_texto') !== '' ? Site::obter('sobre_texto') : Site::SOBRE_PADRAO,
            'foto_id' => Site::fotoSobreId(),
        ],
        'cursos' => Site::cursos(),
        'ferias' => ['inicio' => Site::obter('ferias_inicio'), 'fim' => Site::obter('ferias_fim'), 'mensagem' => Site::obter('ferias_mensagem')],
        'banner' => Site::banner(),
        'avisoDias' => cfg('feriasAvisoDias'),
    ];
}

function rota_admin_ver_site(array $m): void
{
    Auth::exigirAdmin();
    Http::json(200, admin_site_dados());
}

function rota_admin_salvar_sobre(array $m): void
{
    Auth::exigirAdmin();
    $b = Http::corpo();
    if (strlen(json_encode($b)) > 9000) {
        Http::erro(413, 'Texto grande demais.');
    }
    $texto = str_replace("\r\n", "\n", Http::texto($b['texto'] ?? '', 3000));
    // Texto igual ao padrão (ou vazio) = continua usando o padrão do site
    if ($texto === Site::SOBRE_PADRAO) {
        $texto = '';
    }

    $foto = $b['foto_id'] ?? null;
    if ($foto !== null) {
        $foto = Http::inteiro($foto);
        if ($foto === null || !Imagem::existe($foto)) {
            Http::erro(400, 'Foto inválida. Envie a foto de novo.');
        }
    }

    $lista = $b['cursos'] ?? [];
    if (!is_array($lista) || count($lista) > 30) {
        Http::erro(400, 'Cursos inválidos (máximo de 30).');
    }
    $cursos = [];
    foreach ($lista as $c) {
        if (!is_array($c)) {
            Http::erro(400, 'Cursos inválidos.');
        }
        $t = Http::texto($c['titulo'] ?? '', 150);
        $d = Http::texto($c['detalhe'] ?? '', 200);
        if ($t === '' && $d === '') {
            continue; // linha em branco: ignora
        }
        if ($t === '') {
            Http::erro(400, 'Todo curso precisa de um nome.');
        }
        $cursos[] = [$t, $d];
    }

    DB::transacao(static function () use ($texto, $foto, $cursos): void {
        Site::definir('sobre_texto', $texto);
        if ($foto === null) {
            Site::apagar('sobre_foto_id');
        } else {
            Site::definir('sobre_foto_id', (string) $foto);
        }
        DB::exec('DELETE FROM cursos');
        foreach ($cursos as $i => [$t, $d]) {
            DB::exec('INSERT INTO cursos (titulo, detalhe, ordem) VALUES (?, ?, ?)', [$t, $d, $i + 1]);
        }
    });
    Imagem::limparOrfas();
    Http::json(200, admin_site_dados());
}

function rota_admin_salvar_ferias(array $m): void
{
    Auth::exigirAdmin();
    $b = Http::corpo();
    $ini = Http::texto($b['inicio'] ?? '', 10);
    $fim = Http::texto($b['fim'] ?? '', 10);
    $msg = Http::texto($b['mensagem'] ?? '', 200);
    $conflitos = [];

    if ($ini === '' && $fim === '') { // apagar o aviso de férias
        Site::apagar('ferias_inicio');
        Site::apagar('ferias_fim');
        Site::apagar('ferias_mensagem');
    } else {
        if (!Tempo::dataValida($ini) || !Tempo::dataValida($fim)) {
            Http::erro(400, 'Informe a data em que as férias começam e a data em que terminam.');
        }
        if ($fim < $ini) {
            Http::erro(400, 'A data final não pode ser antes da inicial.');
        }
        $hoje = substr(Tempo::agora(), 0, 10);
        if ($fim < $hoje) {
            Http::erro(400, 'Essas férias já terminaram. Escolha datas de hoje em diante.');
        }
        if ($ini > substr(Tempo::deMin(Tempo::paraMin($hoje . 'T00:00') + 730 * 1440), 0, 10)) {
            Http::erro(400, 'As férias estão longe demais (máximo de 2 anos).');
        }
        DB::transacao(static function () use ($ini, $fim, $msg): void {
            Site::definir('ferias_inicio', $ini);
            Site::definir('ferias_fim', $fim);
            Site::definir('ferias_mensagem', $msg);
        });

        // Quem já estava marcada dentro das férias: a Kemily precisa remarcar ou avisar
        $de = max(Tempo::paraBanco($ini . 'T00:00'), Tempo::paraBanco(Tempo::agora()));
        $ate = Tempo::paraBanco(Tempo::deMin(Tempo::paraMin($fim . 'T00:00') + 1440));
        $conflitos = array_map('fmt_datas', DB::linhas(
            "SELECT a.id, a.inicio, a.fim, s.nome AS servico, u.nome AS cliente, u.telefone
               FROM agendamentos a
               JOIN servicos s ON s.id = a.servico_id
               JOIN usuarios u ON u.id = a.usuario_id
              WHERE a.status = 'agendado' AND a.inicio >= ? AND a.inicio < ? ORDER BY a.inicio LIMIT 50",
            [$de, $ate]
        ));
    }
    Http::json(200, ['conflitos' => $conflitos] + admin_site_dados());
}
