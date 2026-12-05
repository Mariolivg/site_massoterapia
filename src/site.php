<?php
// Textos e avisos que a Kemily edita no painel: "Sobre mim", foto, férias. Mais o cuidado com as imagens enviadas.
declare(strict_types=1);

final class Site
{
    /** Texto do "Sobre mim" que aparece enquanto ela ainda não escreveu o próprio (parágrafos separados por linha em branco). */
    public const SOBRE_PADRAO = "Especialista em massoterapia e bem-estar, com foco em proporcionar atendimento personalizado para alívio de dores e renovação do equilíbrio físico e mental.\n\nCada atendimento é pensado para respeitar as necessidades de cada pessoa, proporcionando um momento de cuidado, relaxamento e conexão com o próprio corpo.\n\nNosso espaço oferece um ambiente calmo e acolhedor, preparado para que você tenha uma experiência de cuidado e bem-estar.";

    private static ?array $cache = null;

    private static function todos(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (DB::linhas('SELECT chave, valor FROM configuracoes') as $l) {
                self::$cache[$l['chave']] = $l['valor'];
            }
        }
        return self::$cache;
    }

    public static function obter(string $chave, string $padrao = ''): string
    {
        return self::todos()[$chave] ?? $padrao;
    }

    public static function definir(string $chave, string $valor): void
    {
        DB::exec('REPLACE INTO configuracoes (chave, valor) VALUES (?, ?)', [$chave, $valor]);
        self::$cache = null;
    }

    public static function apagar(string $chave): void
    {
        DB::exec('DELETE FROM configuracoes WHERE chave = ?', [$chave]);
        self::$cache = null;
    }

    private static function diaSeguinte(string $data): string
    {
        return substr(Tempo::deMin(Tempo::paraMin($data . 'T00:00') + 1440), 0, 10);
    }

    /** @return array{inicio: string, fim: string, mensagem: string}|null as férias salvas (ou null se não há) */
    public static function ferias(): ?array
    {
        $i = self::obter('ferias_inicio');
        $f = self::obter('ferias_fim');
        if (!Tempo::dataValida($i) || !Tempo::dataValida($f) || $f < $i) {
            return null;
        }
        return ['inicio' => $i, 'fim' => $f, 'mensagem' => self::obter('ferias_mensagem')];
    }

    public static function emFerias(string $data): bool
    {
        $f = self::ferias();
        return $f !== null && $data >= $f['inicio'] && $data <= $f['fim'];
    }

    /**
     * O aviso que aparece no topo do site, ou null se não é hora de mostrar:
     * "agora" durante as férias; "previsao" nos dias antes de começarem (cfg feriasAvisoDias).
     */
    public static function banner(): ?array
    {
        $f = self::ferias();
        if ($f === null) {
            return null;
        }
        $hoje = substr(Tempo::agora(), 0, 10);
        if ($hoje > $f['fim']) {
            return null;
        }
        if ($hoje >= $f['inicio']) {
            $tipo = 'agora';
        } else {
            $faltam = (Tempo::paraMin($f['inicio'] . 'T00:00') - Tempo::paraMin($hoje . 'T00:00')) / 1440;
            if ($faltam > cfg('feriasAvisoDias')) {
                return null;
            }
            $tipo = 'previsao';
        }
        return $f + ['tipo' => $tipo, 'volta' => self::diaSeguinte($f['fim'])];
    }

    public static function fotoSobreId(): ?int
    {
        $v = self::obter('sobre_foto_id');
        return preg_match('/^\d+$/', $v) === 1 ? (int) $v : null;
    }

    public static function cursos(): array
    {
        return array_map(
            static fn(array $c): array => ['id' => (int) $c['id'], 'titulo' => $c['titulo'], 'detalhe' => $c['detalhe']],
            DB::linhas('SELECT id, titulo, detalhe FROM cursos ORDER BY ordem, id')
        );
    }
}

final class Imagem
{
    public const MAX_BYTES = 2097152; // 2 MB (o painel já reduz a foto antes de enviar, então costuma ter bem menos)
    private const TIPOS = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    /** @return array{0: ?string, 1: ?string} [tipo (mime), mensagem de erro] — confere o conteúdo de verdade, não só o nome */
    public static function validar(string $bin): array
    {
        if ($bin === '') {
            return [null, 'Nenhuma imagem enviada.'];
        }
        if (strlen($bin) > self::MAX_BYTES) {
            return [null, 'Imagem grande demais (máximo 2 MB).'];
        }
        $info = @getimagesizefromstring($bin);
        if ($info === false || !isset(self::TIPOS[$info[2]])) {
            return [null, 'Envie uma imagem JPG, PNG ou WEBP.'];
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > 6000 || $info[1] > 6000) {
            return [null, 'Dimensões da imagem fora do permitido.'];
        }
        return [self::TIPOS[$info[2]], null];
    }

    public static function guardar(string $bin, string $mime): int
    {
        DB::exec('INSERT INTO imagens (mime, dados) VALUES (?, ?)', [$mime, $bin]);
        return DB::ultimoId();
    }

    public static function existe(int $id): bool
    {
        return DB::linha('SELECT 1 FROM imagens WHERE id = ?', [$id]) !== null;
    }

    /** Apaga fotos que não são mais usadas por ninguém (as enviadas há menos de 1 hora ficam, pois podem estar em uso agora). */
    public static function limparOrfas(): void
    {
        DB::exec(
            "DELETE FROM imagens
              WHERE criado_em < (NOW() - INTERVAL 1 HOUR)
                AND id NOT IN (SELECT imagem_id FROM servicos WHERE imagem_id IS NOT NULL)
                AND id NOT IN (SELECT CAST(valor AS UNSIGNED) FROM configuracoes WHERE chave = 'sobre_foto_id' AND valor REGEXP '^[0-9]+$')"
        );
    }
}
