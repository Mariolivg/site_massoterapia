<?php
// ============================================================
// CONFIGURAÇÕES DA AGENDA
// Tudo que a Kemily pode querer mudar fica aqui, em um lugar só.
// ============================================================
declare(strict_types=1);

function cfg(string $chave)
{
    static $c = null;
    if ($c === null) {
        $hora = static function (string $nome, string $padrao): string {
            $v = getenv($nome);
            return ($v !== false && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) ? $v : $padrao;
        };
        $c = [
            'fusoHorario' => 'America/Sao_Paulo',

            // ATENÇÃO: dias e horários de atendimento agora são ajustados pela Kemily no painel
            // (aba "Horários") e ficam guardados no banco. Os valores abaixo são só o PONTO DE PARTIDA
            // usado uma única vez, quando o banco ainda não tem horários cadastrados.
            // Dias: 0 = domingo, 1 = segunda ... 6 = sábado. ABRE e FECHA podem vir do arquivo .env.
            // A última sessão do dia precisa TERMINAR até o "fecha".
            // Fora do expediente só a Kemily consegue marcar (encaixe, no painel dela).
            'diasAtendimento' => [1, 2, 3, 4, 5],

            // O aviso de férias aparece no site quantos dias antes de elas começarem (durante as férias aparece sempre)
            'feriasAvisoDias' => 30,
            'abre' => $hora('ABRE', '08:00'),
            'fecha' => $hora('FECHA', '17:00'),

            // De quanto em quanto tempo aparecem horários para escolher
            'passoMinutos' => 30,

            // Folga entre uma sessão e outra (respirar e arrumar a sala)
            'intervaloMinutos' => 15,

            // O cliente só cancela/remarca sozinho com pelo menos X horas de antecedência
            'antecedenciaCancelarHoras' => 24,

            // Não aceita agendamento para daqui a menos de X horas
            'antecedenciaMinimaAgendarHoras' => 2,

            // Até quantos dias à frente o cliente consegue agendar
            'janelaDias' => 60,

            // Quantos agendamentos futuros ativos cada cliente pode ter ao mesmo tempo
            'maxAgendamentosFuturos' => 3,

            // Endereço do atendimento (aparece na mensagem de lembrete e, se mudar aqui, também no site: veja home.js).
            // Pode ser mudado no arquivo .env (ENDERECO).
            'endereco' => getenv('ENDERECO') ?: 'Casa Plena Rosalina Aguiar - R. João Nicomedes Lentz, 603 - Garopaba-SC',

            // WhatsApp profissional (55 + DDD + número, sem espaços)
            'whatsapp' => getenv('WHATSAPP') ?: '5551900000000',

            // Cookie de login só trafega em https quando COOKIE_SECURE=true
            'cookieSecure' => getenv('COOKIE_SECURE') === 'true',

            // Banco de dados (os valores vêm do docker-compose.yml)
            'db' => [
                'host' => getenv('DB_HOST') ?: 'banco',
                'nome' => getenv('DB_NAME') ?: 'site_massoterapia',
                'usuario' => getenv('DB_USER') ?: 'app',
                'senha' => getenv('DB_SENHA') !== false ? getenv('DB_SENHA') : 'trocar-esta-senha',
            ],
        ];
    }
    return $c[$chave];
}
