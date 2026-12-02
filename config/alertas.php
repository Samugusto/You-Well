<?php

// As leituras próximas dos limites geram avisos instáveis; as que os excedem são críticas.
// Valor < 'minimo' é baixo (crítico); valor > 'maximo' é alto (crítico).
// Os próprios limites contam como normais.
// 'margem_aviso': distância do limite em que já se avisa que está chegando perto
// (se não for informada, usa 10% da faixa normal).
// 'minimo' ou 'maximo' null significa sem limite naquele lado.
const LIMITES_SENSORES = [
    'temperatura' => [
        'nome' => 'Temperatura',
        'unidade' => '°C',
        'minimo' => 18.0, // abaixo de 18°C = crítico (baixa)
        'maximo' => 25.0, // acima de 25°C = crítico (alta); normal: 18 a 25°C
        'margem_aviso' => 1.0, // 18 a 19°C e 24 a 25°C = chegando perto do limite
        'alto' => 'alta',
        'baixo' => 'baixa',
        'estavel' => 'estável',
    ],
    'qualidade_ar' => [
        'nome' => 'Qualidade do ar',
        'unidade' => ' ppm',
        'minimo' => null,
        'maximo' => 1000.0,
        'alto' => 'ruim',
        'baixo' => 'ruim',
        'estavel' => 'boa',
    ],
    'ruido' => [
        'nome' => 'Ruído',
        'unidade' => ' dB',
        'minimo' => null,
        'maximo' => 85.0, // limite de exposição de 8h (NR-15)
        'alto' => 'alto',
        'baixo' => 'baixo',
        'estavel' => 'estável',
    ],
];

// Busca o valor mais recente de um sensor (tabelas temperatura, ruido,
// qualidade_ar: colunas id_<tabela>, id_setor, valor, data_hora).
function buscarUltimoValorSensor(mysqli $con, string $tabela, int $idSetor): ?array
{
    if ($idSetor <= 0 || !array_key_exists($tabela, LIMITES_SENSORES)) return null;

    $colunaId = 'id_' . $tabela;
    $sql = "SELECT valor, data_hora FROM `{$tabela}` WHERE id_setor = ? ORDER BY data_hora DESC, `{$colunaId}` DESC LIMIT 1";

    try {
        $stmt = mysqli_prepare($con, $sql);
        if (!$stmt) return null;
        mysqli_stmt_bind_param($stmt, 'i', $idSetor);
        mysqli_stmt_execute($stmt);
        $resultado = mysqli_stmt_get_result($stmt);
        $medicao = $resultado ? mysqli_fetch_assoc($resultado) : null;
        mysqli_stmt_close($stmt);
    } catch (Throwable $erro) {
        error_log("Erro ao buscar {$tabela} do setor {$idSetor}: " . $erro->getMessage());
        return null;
    }

    return $medicao ?: null;
}

// Adiciona a medição mais recente de cada sensor a cada setor.
function anexarUltimasMedicoes(mysqli $con, array $setores): array
{
    foreach ($setores as &$setor) {
        foreach (array_keys(LIMITES_SENSORES) as $sensor) {
            $medicao = buscarUltimoValorSensor($con, $sensor, (int) $setor['id_setor']);
            $setor[$sensor] = $medicao['valor'] ?? null;
            $setor[$sensor . '_data'] = $medicao['data_hora'] ?? null;
        }
    }
    unset($setor);

    return $setores;
}

// Classifica leituras fora ou próximas dos limites; leituras normais não geram aviso.
function classificarSensor(string $sensor, float $valor): array
{
    $limite = LIMITES_SENSORES[$sensor];
    $casas = $sensor === 'qualidade_ar' ? 0 : 1;
    $valorFormatado = number_format($valor, $casas, ',', '.') . $limite['unidade'];
    $nome = $limite['nome'];
    $amplitude = $limite['minimo'] !== null && $limite['maximo'] !== null
        ? $limite['maximo'] - $limite['minimo']
        : abs($limite['maximo'] ?? $limite['minimo'] ?? 0);
    $faixaInstavel = $limite['margem_aviso'] ?? $amplitude * 0.1;
    $unidadeLimite = $limite['unidade'];
    $casasLimite = $sensor === 'temperatura' ? 0 : $casas;

    if ($limite['maximo'] !== null && $valor > $limite['maximo']) {
        return [
            'nivel' => 'critico',
            'texto' => "Crítico: {$nome} {$limite['alto']}: {$valorFormatado}",
            'classe' => 'janelinhaA',
            'excesso' => ($valor - $limite['maximo']) / max(abs($limite['maximo']), 1),
        ];
    }

    if ($limite['minimo'] !== null && $valor < $limite['minimo']) {
        return [
            'nivel' => 'critico',
            'texto' => "Crítico: {$nome} {$limite['baixo']}: {$valorFormatado}",
            'classe' => 'janelinhaA',
            'excesso' => ($limite['minimo'] - $valor) / max(abs($limite['minimo']), 1),
        ];
    }

    if ($limite['maximo'] !== null && $faixaInstavel > 0 && $valor >= $limite['maximo'] - $faixaInstavel) {
        return [
            'nivel' => 'instavel',
            'texto' => "Instável: {$nome} chegando perto do limite máximo (" . number_format($limite['maximo'], $casasLimite, ',', '.') . "{$unidadeLimite}): {$valorFormatado}",
            'classe' => 'janelinhaM',
            'excesso' => ($valor - ($limite['maximo'] - $faixaInstavel)) / max($faixaInstavel, 1),
        ];
    }

    if ($limite['minimo'] !== null && $faixaInstavel > 0 && $valor <= $limite['minimo'] + $faixaInstavel) {
        return [
            'nivel' => 'instavel',
            'texto' => "Instável: {$nome} chegando perto do limite mínimo (" . number_format($limite['minimo'], $casasLimite, ',', '.') . "{$unidadeLimite}): {$valorFormatado}",
            'classe' => 'janelinhaM',
            'excesso' => (($limite['minimo'] + $faixaInstavel) - $valor) / max($faixaInstavel, 1),
        ];
    }

    return [
        'nivel' => 'estavel',
        'texto' => '',
        'classe' => '',
        'excesso' => 0.0,
    ];
}

// Quantidade máxima de alertas guardados. Ao passar disso, os mais velhos são apagados.
const LIMITE_ALERTAS = 10;

// Cria as tabelas de alertas:
// - alertas: histórico (no máximo LIMITE_ALERTAS linhas);
// - alertas_controle: última medição já transformada em alerta por setor/sensor,
//   para não gerar o mesmo alerta de novo a cada carregamento da página.
function garantirTabelasAlertas(mysqli $con): void
{
    $sqlAlertas = "CREATE TABLE IF NOT EXISTS alertas (id_alerta INT NOT NULL AUTO_INCREMENT, id_setor INT NOT NULL, sensor VARCHAR(20) NOT NULL, nivel VARCHAR(10) NOT NULL, texto VARCHAR(255) NOT NULL, classe VARCHAR(20) NOT NULL, excesso DECIMAL(12,4) NOT NULL DEFAULT 0, data_medicao DATETIME NOT NULL, criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id_alerta), KEY idx_alertas_setor (id_setor)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!mysqli_query($con, $sqlAlertas)) throw new RuntimeException('Não foi possível preparar a tabela de alertas.');

    $sqlControle = "CREATE TABLE IF NOT EXISTS alertas_controle (id_setor INT NOT NULL, sensor VARCHAR(20) NOT NULL, ultima_medicao DATETIME NOT NULL, PRIMARY KEY (id_setor, sensor)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!mysqli_query($con, $sqlControle)) throw new RuntimeException('Não foi possível preparar o controle de alertas.');
}

// Gera um alerta para cada medição nova (temperatura, qualidade do ar, ruído)
// e mantém só os LIMITE_ALERTAS mais recentes. Espera setores preenchidos
// por anexarUltimasMedicoes.
function registrarAlertas(mysqli $con, array $setores): void
{
    garantirTabelasAlertas($con);

    $controle = [];
    $resultado = mysqli_query($con, 'SELECT id_setor, sensor, ultima_medicao FROM alertas_controle');
    while ($resultado && ($linha = mysqli_fetch_assoc($resultado))) {
        $controle[$linha['id_setor'] . '|' . $linha['sensor']] = $linha['ultima_medicao'];
    }

    $leiturasNovas = [];
    $novos = [];
    foreach ($setores as $setor) {
        $idSetor = (int) $setor['id_setor'];
        foreach (array_keys(LIMITES_SENSORES) as $sensor) {
            $valor = $setor[$sensor] ?? null;
            $dataMedicao = $setor[$sensor . '_data'] ?? null;
            if (!is_numeric($valor) || !$dataMedicao) continue;

            $ultima = $controle[$idSetor . '|' . $sensor] ?? null;
            if ($ultima !== null && strtotime($dataMedicao) <= strtotime($ultima)) continue;

            $leitura = ['id_setor' => $idSetor, 'sensor' => $sensor, 'data' => $dataMedicao];
            $leiturasNovas[] = $leitura;
            $classificacao = classificarSensor($sensor, (float) $valor);
            if ($classificacao['nivel'] !== 'estavel') {
                $novos[] = $leitura + $classificacao;
            }
        }
    }
    if (!$leiturasNovas) return;

    if ($novos) {
        // Insere da medição mais antiga para a mais nova, para que o id reflita a idade do alerta.
        usort($novos, fn ($a, $b) => strtotime($a['data']) <=> strtotime($b['data']));
    }

    mysqli_begin_transaction($con);
    try {
        $stmtControle = mysqli_prepare($con, 'INSERT INTO alertas_controle (id_setor, sensor, ultima_medicao) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE ultima_medicao = VALUES(ultima_medicao)');
        if (!$stmtControle) throw new RuntimeException('Não foi possível preparar o controle das medições.');

        $stmtAlerta = $novos
            ? mysqli_prepare($con, 'INSERT INTO alertas (id_setor, sensor, nivel, texto, classe, excesso, data_medicao) VALUES (?, ?, ?, ?, ?, ?, ?)')
            : null;
        if ($novos && !$stmtAlerta) throw new RuntimeException('Não foi possível preparar o registro dos alertas.');

        foreach ($leiturasNovas as $leitura) {
            mysqli_stmt_bind_param($stmtControle, 'iss', $leitura['id_setor'], $leitura['sensor'], $leitura['data']);
            mysqli_stmt_execute($stmtControle);
        }

        foreach ($novos as $alerta) {
            $excesso = (float) $alerta['excesso'];
            mysqli_stmt_bind_param($stmtAlerta, 'issssds', $alerta['id_setor'], $alerta['sensor'], $alerta['nivel'], $alerta['texto'], $alerta['classe'], $excesso, $alerta['data']);
            mysqli_stmt_execute($stmtAlerta);
        }
        if ($stmtAlerta) mysqli_stmt_close($stmtAlerta);
        mysqli_stmt_close($stmtControle);

        if ($novos) {
            // Mantém apenas os LIMITE_ALERTAS mais recentes; apaga os mais velhos.
            mysqli_query($con, 'DELETE FROM alertas WHERE id_alerta NOT IN (SELECT id_alerta FROM (SELECT id_alerta FROM alertas ORDER BY id_alerta DESC LIMIT ' . (int) LIMITE_ALERTAS . ') AS recentes)');
        }

        mysqli_commit($con);
    } catch (Throwable $erro) {
        mysqli_rollback($con);
        throw $erro;
    }
}

// Lista os alertas guardados. $idsSetores = null lista de todos os setores
// (admin); um array limita aos setores informados (gerente).
// Ordem: críticos primeiro, depois os que mais passaram do limite, depois os mais novos.
// Registra os alertas de uma leitura recebida pela API do ESP32, no momento em
// que ela chega (assim nenhuma leitura fora da faixa fica sem alerta, mesmo que
// ninguém esteja com o painel aberto). $medicoes = ['temperatura' => valor, ...].
// Também atualiza alertas_controle, para o painel não registrar a mesma leitura de novo.
function registrarAlertasLeitura(mysqli $con, int $idSetor, array $medicoes, string $dataMedicao): void
{
    if ($idSetor <= 0) return;
    garantirTabelasAlertas($con);

    mysqli_begin_transaction($con);
    try {
        $stmtControle = mysqli_prepare($con, 'INSERT INTO alertas_controle (id_setor, sensor, ultima_medicao) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE ultima_medicao = GREATEST(ultima_medicao, VALUES(ultima_medicao))');
        $stmtAlerta = mysqli_prepare($con, 'INSERT INTO alertas (id_setor, sensor, nivel, texto, classe, excesso, data_medicao) VALUES (?, ?, ?, ?, ?, ?, ?)');
        if (!$stmtControle || !$stmtAlerta) throw new RuntimeException('Não foi possível preparar o registro dos alertas.');

        $houveAlerta = false;
        foreach ($medicoes as $sensor => $valor) {
            if (!array_key_exists($sensor, LIMITES_SENSORES) || !is_numeric($valor)) continue;

            mysqli_stmt_bind_param($stmtControle, 'iss', $idSetor, $sensor, $dataMedicao);
            mysqli_stmt_execute($stmtControle);

            $classificacao = classificarSensor($sensor, (float) $valor);
            if ($classificacao['nivel'] === 'estavel') continue;

            $excesso = (float) $classificacao['excesso'];
            mysqli_stmt_bind_param($stmtAlerta, 'issssds', $idSetor, $sensor, $classificacao['nivel'], $classificacao['texto'], $classificacao['classe'], $excesso, $dataMedicao);
            mysqli_stmt_execute($stmtAlerta);
            $houveAlerta = true;
        }
        mysqli_stmt_close($stmtControle);
        mysqli_stmt_close($stmtAlerta);

        if ($houveAlerta) {
            // Mantém apenas os LIMITE_ALERTAS mais recentes; apaga os mais velhos.
            mysqli_query($con, 'DELETE FROM alertas WHERE id_alerta NOT IN (SELECT id_alerta FROM (SELECT id_alerta FROM alertas ORDER BY id_alerta DESC LIMIT ' . (int) LIMITE_ALERTAS . ') AS recentes)');
        }

        mysqli_commit($con);
    } catch (Throwable $erro) {
        mysqli_rollback($con);
        throw $erro;
    }
}

function listarAlertas(mysqli $con, ?array $idsSetores = null): array
{
    garantirTabelasAlertas($con);

    $sql = "SELECT a.id_alerta, a.id_setor, s.nome AS setor, a.sensor, a.nivel, a.texto, a.classe, a.excesso, a.data_medicao, a.criado_em FROM alertas a INNER JOIN setores s ON s.id_setor = a.id_setor WHERE a.nivel IN ('critico', 'instavel')";
    if ($idsSetores !== null) {
        $idsSetores = array_values(array_filter(array_map('intval', $idsSetores), fn ($id) => $id > 0));
        if (!$idsSetores) return [];
        $sql .= ' AND a.id_setor IN (' . implode(',', $idsSetores) . ')';
    }

    $resultado = mysqli_query($con, $sql);
    $alertas = [];
    while ($resultado && ($linha = mysqli_fetch_assoc($resultado))) $alertas[] = $linha;

    // Ordem: pelo horário em que o alerta foi gerado, do mais novo para o mais velho.
    usort($alertas, function ($a, $b) {
        $porHorario = strcmp((string) $b['criado_em'], (string) $a['criado_em']);
        return $porHorario !== 0 ? $porHorario : (int) $b['id_alerta'] <=> (int) $a['id_alerta'];
    });

    return $alertas;
}

// Resumo da página inicial: média das últimas leituras de cada sensor entre
// os setores informados (preenchidos por anexarUltimasMedicoes).
// Retorna null no sensor que ainda não tem nenhuma leitura.
function calcularResumoInicio(array $setores): array
{
    $resumo = [];
    foreach (array_keys(LIMITES_SENSORES) as $sensor) {
        $valores = array_map('floatval', array_filter(array_column($setores, $sensor), 'is_numeric'));
        $resumo[$sensor] = $valores ? array_sum($valores) / count($valores) : null;
    }
    return $resumo;
}

// Últimas $limite leituras de um sensor de um setor, da mais antiga para a mais nova.
function buscarHistoricoSensor(mysqli $con, string $tabela, int $idSetor, int $limite = 24): array
{
    if ($idSetor <= 0 || !array_key_exists($tabela, LIMITES_SENSORES)) return [];

    $colunaId = 'id_' . $tabela;
    $sql = "SELECT valor, data_hora FROM `{$tabela}` WHERE id_setor = ? ORDER BY data_hora DESC, `{$colunaId}` DESC LIMIT ?";

    $historico = [];
    try {
        $stmt = mysqli_prepare($con, $sql);
        if (!$stmt) return [];
        mysqli_stmt_bind_param($stmt, 'ii', $idSetor, $limite);
        mysqli_stmt_execute($stmt);
        $resultado = mysqli_stmt_get_result($stmt);
        while ($resultado && ($linha = mysqli_fetch_assoc($resultado))) {
            $historico[] = ['valor' => (float) $linha['valor'], 'data_hora' => $linha['data_hora']];
        }
        mysqli_stmt_close($stmt);
    } catch (Throwable $erro) {
        error_log("Erro ao buscar histórico de {$tabela} do setor {$idSetor}: " . $erro->getMessage());
        return [];
    }

    return array_reverse($historico);
}

// Conta quantas leituras do histórico ficaram baixas, estáveis ou altas.
function calcularDistribuicaoSensor(string $sensor, array $historico): array
{
    $limite = LIMITES_SENSORES[$sensor];
    $distribuicao = ['baixo' => 0, 'estavel' => 0, 'alto' => 0];
    foreach ($historico as $leitura) {
        $valor = (float) $leitura['valor'];
        if ($limite['maximo'] !== null && $valor > $limite['maximo']) $distribuicao['alto']++;
        elseif ($limite['minimo'] !== null && $valor < $limite['minimo']) $distribuicao['baixo']++;
        else $distribuicao['estavel']++;
    }
    return $distribuicao;
}

// Monta os dados dos gráficos (página inicial e páginas de cada sensor)
// para os setores informados (preenchidos por anexarUltimasMedicoes).
function montarDadosGraficos(mysqli $con, array $setores): array
{
    $dadosSetores = [];
    foreach ($setores as $setor) {
        $idSetor = (int) $setor['id_setor'];
        $item = ['id_setor' => $idSetor, 'nome' => $setor['nome'], 'atual' => [], 'historico' => [], 'distribuicao' => []];
        foreach (array_keys(LIMITES_SENSORES) as $sensor) {
            $historico = buscarHistoricoSensor($con, $sensor, $idSetor);
            $item['atual'][$sensor] = is_numeric($setor[$sensor] ?? null) ? (float) $setor[$sensor] : null;
            $item['historico'][$sensor] = $historico;
            $item['distribuicao'][$sensor] = calcularDistribuicaoSensor($sensor, $historico);
        }
        $dadosSetores[] = $item;
    }

    $limites = [];
    foreach (LIMITES_SENSORES as $sensor => $limite) {
        $limites[$sensor] = ['nome' => $limite['nome'], 'unidade' => trim($limite['unidade']), 'minimo' => $limite['minimo'], 'maximo' => $limite['maximo']];
    }

    return [
        'success' => true,
        'atualizado_em' => date('Y-m-d H:i:s'),
        'medias' => calcularResumoInicio($setores),
        'limites' => $limites,
        'setores' => $dadosSetores,
    ];
}
