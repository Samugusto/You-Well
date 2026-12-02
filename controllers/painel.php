<?php
session_start();
require_once __DIR__ . "/../config/conexao.php";
require_once __DIR__ . "/../config/base_url.php";
require_once __DIR__ . "/../config/setores.php";
require_once __DIR__ . "/../config/alertas.php";

$basePath = youwellBasePath();

if (!isset($_SESSION['id_usuario'])) {
    header("Location: {$basePath}/entrar/");
    exit();
}

if (!in_array($_SESSION['papel'] ?? null, ["admin", "gerente"], true)) {
    header("Location: {$basePath}/entrar/");
    exit();
}

$podeCriarSetores = $_SESSION['papel'] === 'admin';
$mensagemPerfil = '';
$tipoMensagemPerfil = '';
$mensagemSetor = '';
$tipoMensagemSetor = '';
$nomeSetorFormulario = '';
$idGerenteFormulario = 0;
$mensagemGerente = '';
$tipoMensagemGerente = '';
$setorGerenteFormulario = '';
$tokenDispositivo = null;
$abaAtiva = 'panel-informacoes';
$nomePerfilFormulario = (string) $_SESSION['nome'];
if (empty($_SESSION['token_configuracoes'])) {
    $_SESSION['token_configuracoes'] = bin2hex(random_bytes(32));
}

$con = conectar();
$idUsuario = (int) $_SESSION['id_usuario'];
$erroTabelaSetores = false;
try {
    garantirTabelaSetores($con);
} catch (Throwable $erro) {
    $erroTabelaSetores = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'atualizar_perfil') {
    $abaAtiva = 'panel-perfil';
    $nome = isset($_POST['nome']) && is_string($_POST['nome']) ? trim($_POST['nome']) : '';
    $nomePerfilFormulario = $nome;
    $token = isset($_POST['token_configuracoes']) && is_string($_POST['token_configuracoes'])
        ? $_POST['token_configuracoes']
        : '';
    $dadosFoto = null;
    $erroValidacao = '';
    $imagemCropada = isset($_POST['foto_perfil_cropada']) && is_string($_POST['foto_perfil_cropada'])
        ? $_POST['foto_perfil_cropada']
        : '';

    if (!hash_equals($_SESSION['token_configuracoes'], $token)) {
        $erroValidacao = 'Sua sessão expirou. Atualize a página e tente novamente.';
    } elseif ($nome === '' || strlen($nome) > 255) {
        $erroValidacao = 'Informe um nome válido com até 255 bytes.';
    } elseif ($imagemCropada !== '') {
        if (!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/]*={0,2})$#D', $imagemCropada, $partesImagem)) {
            $erroValidacao = 'A imagem ajustada não está em um formato válido.';
        } else {
            $dadosFoto = base64_decode($partesImagem[2], true);
            $infoImagem = $dadosFoto === false ? false : @getimagesizefromstring($dadosFoto);
            $tiposPermitidos = ['image/jpeg', 'image/png', 'image/webp'];

            if ($dadosFoto === false || strlen($dadosFoto) > 5 * 1024 * 1024) {
                $erroValidacao = 'A foto ajustada deve ter no máximo 5 MB.';
            } elseif (
                $infoImagem === false
                || !in_array($infoImagem['mime'], $tiposPermitidos, true)
                || $infoImagem['mime'] !== 'image/' . $partesImagem[1]
            ) {
                $erroValidacao = 'Selecione uma imagem válida nos formatos JPG, PNG ou WEBP.';
            }
        }
    }

    if ($erroValidacao === '') {
        $sql_nome_existente = "SELECT id_usuario FROM usuarios WHERE nome = ? AND id_usuario <> ?";
        $stmt_nome_existente = mysqli_prepare($con, $sql_nome_existente);
        mysqli_stmt_bind_param($stmt_nome_existente, "si", $nome, $idUsuario);
        mysqli_stmt_execute($stmt_nome_existente);
        mysqli_stmt_store_result($stmt_nome_existente);
        $nomeEmUso = mysqli_stmt_num_rows($stmt_nome_existente) > 0;
        mysqli_stmt_close($stmt_nome_existente);

        if ($nomeEmUso) {
            $erroValidacao = 'Este nome já está sendo usado por outra conta.';
        }
    }

    if ($erroValidacao === '') {
        if ($dadosFoto !== null) {
            $sql_atualizar = "UPDATE usuarios SET nome = ?, foto_perfil = ? WHERE id_usuario = ?";
            $stmt_atualizar = mysqli_prepare($con, $sql_atualizar);
            $fotoBanco = null;
            mysqli_stmt_bind_param($stmt_atualizar, "sbi", $nome, $fotoBanco, $idUsuario);
            mysqli_stmt_send_long_data($stmt_atualizar, 1, $dadosFoto);
        } else {
            $sql_atualizar = "UPDATE usuarios SET nome = ? WHERE id_usuario = ?";
            $stmt_atualizar = mysqli_prepare($con, $sql_atualizar);
            mysqli_stmt_bind_param($stmt_atualizar, "si", $nome, $idUsuario);
        }

        if (mysqli_stmt_execute($stmt_atualizar)) {
            $_SESSION['nome'] = $nome;
            // Mantém o nome do responsável gravado nos setores igual ao novo nome.
            try {
                sincronizarNomeGerenteSetores($con, $idUsuario, $nome);
            } catch (Throwable $erro) {
                error_log('Erro ao atualizar nome do gerente nos setores: ' . $erro->getMessage());
            }
            $mensagemPerfil = 'Perfil atualizado com sucesso.';
            $tipoMensagemPerfil = 'sucesso';
        } else {
            $mensagemPerfil = 'Não foi possível salvar as alterações. Tente novamente.';
            $tipoMensagemPerfil = 'erro';
        }
        mysqli_stmt_close($stmt_atualizar);
    } else {
        $mensagemPerfil = $erroValidacao;
        $tipoMensagemPerfil = 'erro';
    }
}

// ======================================================
// ALTERAR SENHA (qualquer usuário logado, para a própria conta)
// Mesmas regras do cadastro: 8+ caracteres, 1 maiúscula, 1 caractere especial;
// a senha é guardada somente como hash (password_hash).
// ======================================================
$mensagemSenha = '';
$tipoMensagemSenha = '';
const SENHA_MAX_TENTATIVAS = 5;
const SENHA_BLOQUEIO_SEGUNDOS = 15 * 60;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'alterar_senha') {
    $abaAtiva = 'panel-senha';
    $token = isset($_POST['token_configuracoes']) && is_string($_POST['token_configuracoes']) ? $_POST['token_configuracoes'] : '';
    $senhaAtual = isset($_POST['senha_atual']) && is_string($_POST['senha_atual']) ? $_POST['senha_atual'] : '';
    $novaSenha = isset($_POST['nova_senha']) && is_string($_POST['nova_senha']) ? $_POST['nova_senha'] : '';
    $confirmarSenha = isset($_POST['confirmar_nova_senha']) && is_string($_POST['confirmar_nova_senha']) ? $_POST['confirmar_nova_senha'] : '';

    // Limite de tentativas com a senha atual errada (por sessão).
    $tentativas = $_SESSION['senha_tentativas'] ?? ['quantidade' => 0, 'desde' => time()];
    if (time() - $tentativas['desde'] > SENHA_BLOQUEIO_SEGUNDOS) {
        $tentativas = ['quantidade' => 0, 'desde' => time()];
    }

    $erroSenha = '';
    if (!hash_equals($_SESSION['token_configuracoes'], $token)) {
        $erroSenha = 'Sua sessão expirou. Atualize a página e tente novamente.';
    } elseif ($tentativas['quantidade'] >= SENHA_MAX_TENTATIVAS) {
        $minutos = (int) ceil((SENHA_BLOQUEIO_SEGUNDOS - (time() - $tentativas['desde'])) / 60);
        $erroSenha = "Muitas tentativas com a senha atual incorreta. Tente novamente em {$minutos} minuto(s).";
    } elseif ($senhaAtual === '' || $novaSenha === '' || $confirmarSenha === '') {
        $erroSenha = 'Preencha todos os campos.';
    } elseif ($novaSenha !== $confirmarSenha) {
        $erroSenha = 'A nova senha e a confirmação não coincidem.';
    } elseif (strlen($novaSenha) < 8) {
        $erroSenha = 'A nova senha deve ter pelo menos 8 caracteres.';
    } elseif (strlen($novaSenha) > 72) {
        $erroSenha = 'A nova senha deve ter no máximo 72 caracteres.';
    } elseif (!preg_match('/[A-Z]/', $novaSenha)) {
        $erroSenha = 'A nova senha deve conter pelo menos uma letra maiúscula.';
    } elseif (!preg_match('/[@#\$%\^&\*\(\)_\+\-=\[\]\{\};":\\\\|,.<>\/?!\'~`]/', $novaSenha)) {
        $erroSenha = 'A nova senha deve conter pelo menos um caractere especial.';
    } elseif ($novaSenha === $senhaAtual) {
        $erroSenha = 'A nova senha deve ser diferente da senha atual.';
    }

    if ($erroSenha === '') {
        try {
            $stmtSenha = mysqli_prepare($con, 'SELECT senha FROM usuarios WHERE id_usuario = ? LIMIT 1');
            mysqli_stmt_bind_param($stmtSenha, 'i', $idUsuario);
            mysqli_stmt_execute($stmtSenha);
            $linhaSenha = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSenha));
            mysqli_stmt_close($stmtSenha);

            if (!$linhaSenha || !password_verify($senhaAtual, (string) $linhaSenha['senha'])) {
                $tentativas['quantidade']++;
                $_SESSION['senha_tentativas'] = $tentativas;
                $restantes = SENHA_MAX_TENTATIVAS - $tentativas['quantidade'];
                $erroSenha = $restantes > 0
                    ? "A senha atual está incorreta. Você ainda tem {$restantes} tentativa(s)."
                    : 'A senha atual está incorreta. Alteração de senha bloqueada por 15 minutos.';
            } else {
                $novoHash = password_hash($novaSenha, PASSWORD_DEFAULT);
                $stmtAtualizar = mysqli_prepare($con, 'UPDATE usuarios SET senha = ? WHERE id_usuario = ?');
                mysqli_stmt_bind_param($stmtAtualizar, 'si', $novoHash, $idUsuario);
                $salvou = mysqli_stmt_execute($stmtAtualizar);
                mysqli_stmt_close($stmtAtualizar);

                if ($salvou) {
                    unset($_SESSION['senha_tentativas']);
                    // Nova sessão e novo token após trocar a senha.
                    session_regenerate_id(true);
                    $_SESSION['token_configuracoes'] = bin2hex(random_bytes(32));
                    $mensagemSenha = 'Senha alterada com sucesso.';
                    $tipoMensagemSenha = 'sucesso';
                } else {
                    $erroSenha = 'Não foi possível alterar a senha agora. Tente novamente.';
                }
            }
        } catch (Throwable $erro) {
            error_log('Erro ao alterar senha do usuário ' . $idUsuario . ': ' . $erro->getMessage());
            $erroSenha = 'Não foi possível alterar a senha agora. Tente novamente.';
        }
    }

    if ($erroSenha !== '') {
        $mensagemSenha = $erroSenha;
        $tipoMensagemSenha = 'erro';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'criar_gerente' && $podeCriarSetores) {
    $nomeGerente = trim((string) ($_POST['nome_gerente'] ?? ''));
    $senhaGerente = (string) ($_POST['senha_gerente'] ?? '');
    $setorGerenteFormulario = trim((string) ($_POST['setor_gerente'] ?? ''));
    if ($nomeGerente === '' || $senhaGerente === '') {
        $mensagemGerente = 'Informe nome e senha do gerente.';
        $tipoMensagemGerente = 'erro';
    } elseif (strlen($senhaGerente) < 8 || !preg_match('/[A-Z]/', $senhaGerente) || !preg_match('/[^A-Za-z0-9]/', $senhaGerente)) {
        $mensagemGerente = 'A senha deve ter 8 caracteres, uma maiúscula e um caractere especial.';
        $tipoMensagemGerente = 'erro';
    } else {
        $setorExiste = $setorGerenteFormulario === '';
        $stmtSetor = mysqli_prepare($con, 'SELECT id_setor FROM setores WHERE id_setor = ? LIMIT 1');
        $idSetorGerente = (int) $setorGerenteFormulario;
        if ($stmtSetor && $idSetorGerente > 0) {
            mysqli_stmt_bind_param($stmtSetor, 'i', $idSetorGerente);
            mysqli_stmt_execute($stmtSetor);
            mysqli_stmt_store_result($stmtSetor);
            $setorExiste = mysqli_stmt_num_rows($stmtSetor) > 0;
            mysqli_stmt_close($stmtSetor);
        }
        if (!$setorExiste) {
            $mensagemGerente = 'Selecione um setor existente válido.';
            $tipoMensagemGerente = 'erro';
        }
        $stmt = $setorGerenteFormulario === '' ? mysqli_prepare($con, 'INSERT INTO usuarios (nome, senha, papel, setor, foto_perfil) SELECT ?, ?, "gerente", NULL, NULL FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM usuarios WHERE nome = ?)') : mysqli_prepare($con, 'INSERT INTO usuarios (nome, senha, papel, setor, foto_perfil) SELECT ?, ?, "gerente", ?, NULL FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM usuarios WHERE nome = ?)');
        $hash = password_hash($senhaGerente, PASSWORD_DEFAULT);
        if ($setorGerenteFormulario === '') mysqli_stmt_bind_param($stmt, 'sss', $nomeGerente, $hash, $nomeGerente);
        else mysqli_stmt_bind_param($stmt, 'ssss', $nomeGerente, $hash, $setorGerenteFormulario, $nomeGerente);
        if ($stmt && mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0) {
            $mensagemGerente = 'Gerente criado com sucesso.';
            $tipoMensagemGerente = 'sucesso';
        } else {
            $mensagemGerente = 'Este nome já está cadastrado ou não foi possível criar a conta.';
            $tipoMensagemGerente = 'erro';
        }
        if ($stmt) mysqli_stmt_close($stmt);
    }
    $abaAtiva = 'panel-setores';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'criar_setor') {
    $abaAtiva = 'panel-setores';
    $nomeSetorFormulario = isset($_POST['nome_setor']) && is_string($_POST['nome_setor'])
        ? trim($_POST['nome_setor'])
        : '';
    $idGerenteFormulario = (int) ($_POST['id_gerente'] ?? 0);

    if (!$podeCriarSetores) {
        http_response_code(403);
        $mensagemSetor = 'Somente administradores podem criar setores.';
        $tipoMensagemSetor = 'erro';
    } elseif ($idGerenteFormulario <= 0) {
        $mensagemSetor = 'Selecione o gerente responsável.';
        $tipoMensagemSetor = 'erro';
    } elseif ($nomeSetorFormulario === '' || strlen($nomeSetorFormulario) > 255) {
        $mensagemSetor = 'Informe um nome válido com até 255 caracteres.';
        $tipoMensagemSetor = 'erro';
    } elseif ($erroTabelaSetores) {
        $mensagemSetor = 'Não foi possível salvar o setor agora. Tente novamente.';
        $tipoMensagemSetor = 'erro';
    } else {
        $resultadoCriacao = criarSetor($con, $idGerenteFormulario, $nomeSetorFormulario);
        if (($resultadoCriacao['status'] ?? '') === 'duplicado') {
            $mensagemSetor = 'Já existe um setor com esse nome.';
            $tipoMensagemSetor = 'erro';
        } elseif (($resultadoCriacao['status'] ?? '') === 'gerente_invalido') {
            $mensagemSetor = 'Selecione um gerente válido.';
            $tipoMensagemSetor = 'erro';
        } elseif (($resultadoCriacao['status'] ?? '') === 'criado') {
            $mensagemSetor = 'Setor criado com sucesso.';
            $tipoMensagemSetor = 'sucesso';
            $tokenDispositivo = $resultadoCriacao['token'] ?? null;
            $nomeSetorFormulario = '';
        } else {
            $mensagemSetor = 'Não foi possível salvar o setor agora. Tente novamente.';
            $tipoMensagemSetor = 'erro';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_setor') {
    $abaAtiva = 'panel-setores';
    $idSetorExcluir = isset($_POST['id_setor']) ? (int) $_POST['id_setor'] : 0;

    if (!$podeCriarSetores) {
        $mensagemSetor = 'Somente administradores podem excluir setores.';
        $tipoMensagemSetor = 'erro';
    } elseif ($idSetorExcluir <= 0) {
        $mensagemSetor = 'Setor inválido para exclusão.';
        $tipoMensagemSetor = 'erro';
    } elseif ($erroTabelaSetores) {
        $mensagemSetor = 'Não foi possível excluir o setor agora. Tente novamente.';
        $tipoMensagemSetor = 'erro';
    } else {
        if (excluirSetor($con, $idSetorExcluir)) {
            $mensagemSetor = 'Setor excluído com sucesso.';
            $tipoMensagemSetor = 'sucesso';
        } else {
            $mensagemSetor = 'Não foi possível excluir o setor. Tente novamente.';
            $tipoMensagemSetor = 'erro';
        }
    }
}

// ======================================================
// EDITAR SETOR / RENOMEAR E EXCLUIR GERENTE (somente admin)
// ======================================================
$acaoAdmin = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['acao'] ?? '') : '';
if (in_array($acaoAdmin, ['editar_setor', 'renomear_gerente', 'excluir_gerente'], true)) {
    $abaAtiva = 'panel-setores';
    $tokenAdmin = isset($_POST['token_configuracoes']) && is_string($_POST['token_configuracoes']) ? $_POST['token_configuracoes'] : '';
    $erroAdmin = '';
    if (!$podeCriarSetores) {
        $erroAdmin = 'Somente administradores podem fazer esta alteração.';
    } elseif (!hash_equals($_SESSION['token_configuracoes'], $tokenAdmin)) {
        $erroAdmin = 'Sua sessão expirou. Atualize a página e tente novamente.';
    } elseif ($erroTabelaSetores) {
        $erroAdmin = 'Não foi possível salvar agora. Tente novamente.';
    }

    if ($acaoAdmin === 'editar_setor') {
        if ($erroAdmin === '') {
            $nomeEditado = isset($_POST['nome_setor']) && is_string($_POST['nome_setor']) ? trim($_POST['nome_setor']) : '';
            $resultadoEdicao = $nomeEditado === '' || strlen($nomeEditado) > 255
                ? 'nome_invalido'
                : editarSetor($con, (int) ($_POST['id_setor'] ?? 0), $nomeEditado, (int) ($_POST['id_gerente'] ?? 0));
            $mensagensEdicao = [
                'atualizado' => 'Setor atualizado com sucesso.',
                'nome_invalido' => 'Informe um nome válido com até 255 caracteres.',
                'nao_encontrado' => 'Setor não encontrado.',
                'gerente_invalido' => 'Selecione um gerente válido.',
                'duplicado' => 'Este gerente já possui um setor com esse nome.',
            ];
            $mensagemSetor = $mensagensEdicao[$resultadoEdicao] ?? 'Não foi possível atualizar o setor. Tente novamente.';
            $tipoMensagemSetor = $resultadoEdicao === 'atualizado' ? 'sucesso' : 'erro';
        } else {
            $mensagemSetor = $erroAdmin;
            $tipoMensagemSetor = 'erro';
        }
    } else {
        if ($erroAdmin === '') {
            $idGerenteAlvo = (int) ($_POST['id_gerente'] ?? 0);
            if ($acaoAdmin === 'renomear_gerente') {
                $resultadoGerente = renomearGerente($con, $idGerenteAlvo, (string) ($_POST['nome_gerente'] ?? ''));
                $mensagensGerente = [
                    'atualizado' => 'Nome do gerente atualizado (também nos setores dele).',
                    'nao_encontrado' => 'Gerente não encontrado.',
                    'nome_em_uso' => 'Este nome já está sendo usado por outra conta.',
                ];
                $sucessoGerente = $resultadoGerente === 'atualizado';
            } else {
                $resultadoGerente = excluirGerente($con, $idGerenteAlvo);
                $mensagensGerente = [
                    'excluido' => 'Gerente excluído com sucesso.',
                    'nao_encontrado' => 'Gerente não encontrado.',
                    'possui_setores' => 'Este gerente ainda é responsável por setores. Troque o gerente desses setores antes de excluí-lo.',
                ];
                $sucessoGerente = $resultadoGerente === 'excluido';
            }
            $mensagemGerente = $mensagensGerente[$resultadoGerente] ?? 'Não foi possível concluir a alteração. Tente novamente.';
            $tipoMensagemGerente = $sucessoGerente ? 'sucesso' : 'erro';
        } else {
            $mensagemGerente = $erroAdmin;
            $tipoMensagemGerente = 'erro';
        }
    }
}

$sql_usuario = "SELECT nome, foto_perfil FROM usuarios WHERE id_usuario = ?";
$stmt_usuario = mysqli_prepare($con, $sql_usuario);
mysqli_stmt_bind_param($stmt_usuario, "i", $idUsuario);
mysqli_stmt_execute($stmt_usuario);
$resultado_usuario = mysqli_stmt_get_result($stmt_usuario);
$usuario = mysqli_fetch_assoc($resultado_usuario);
mysqli_stmt_close($stmt_usuario);

try {
    $gerentes = [];
    $setoresDisponiveis = [];
    if ($podeCriarSetores) {
        $resultadoSetores = mysqli_query($con, "SELECT id_setor, nome FROM setores ORDER BY nome");
        while ($resultadoSetores && ($setorDisponivel = mysqli_fetch_assoc($resultadoSetores))) $setoresDisponiveis[] = $setorDisponivel;
        $gerentes = listarGerentesComSetores($con);
    }
    $setores = $erroTabelaSetores ? [] : ($podeCriarSetores ? listarTodosSetores($con) : listarSetores($con, $idUsuario));
    $setores = anexarUltimasMedicoes($con, $setores);
} catch (Throwable $erro) {
    $setores = [];
    if ($mensagemSetor === '') {
        $mensagemSetor = 'Não foi possível carregar os setores agora. Tente novamente.';
        $tipoMensagemSetor = 'erro';
    }
}

// Alertas de temperatura, qualidade do ar e ruído: cada medição nova vira um
// alerta e só os 10 mais recentes ficam guardados (os mais velhos são apagados).
$alertas = [];
try {
    // Registra alertas de todos os setores, não só dos visíveis para este usuário.
    $todosSetores = $podeCriarSetores ? $setores : anexarUltimasMedicoes($con, listarTodosSetores($con));
    registrarAlertas($con, $todosSetores);
    $alertas = listarAlertas($con, $podeCriarSetores ? null : array_column($setores, 'id_setor'));
} catch (Throwable $erro) {
    error_log('Erro ao processar alertas: ' . $erro->getMessage());
}

// Dados reais da página inicial (somente dos setores visíveis para o usuário).
$resumoInicio = calcularResumoInicio($setores);

// Páginas com gráficos e o sensor que cada uma mostra.
$sensoresPorPagina = ['temperatura' => 'temperatura', 'ruido' => 'ruido', 'qualidadear' => 'qualidade_ar'];
$paginaAtual = $_GET['pagina'] ?? 'inicio';
$dadosGraficos = null;
if ($paginaAtual === 'inicio' || isset($sensoresPorPagina[$paginaAtual])) {
    try {
        $dadosGraficos = montarDadosGraficos($con, $setores);
    } catch (Throwable $erro) {
        error_log('Erro ao montar dados dos gráficos: ' . $erro->getMessage());
    }
}
mysqli_close($con);

$temperaturaGeral = $resumoInicio['temperatura'] !== null
    ? number_format($resumoInicio['temperatura'], 1, ',', '.') . '°'
    : 'Aguardando';
$ruidoGeral = $resumoInicio['ruido'] !== null
    ? number_format($resumoInicio['ruido'], 0, ',', '.') . ' db'
    : 'Aguardando';
$qualidadeArGeral = $resumoInicio['qualidade_ar'] !== null
    ? ($resumoInicio['qualidade_ar'] > LIMITES_SENSORES['qualidade_ar']['maximo'] ? 'Ruim' : 'Boa')
    : 'Aguardando';

$quantidadeAlertas = count($alertas);
$avisosRecentes = $alertas;
usort($avisosRecentes, function ($a, $b) {
    $porData = strcmp((string) $b['data_medicao'], (string) $a['data_medicao']);
    return $porData !== 0 ? $porData : (int) $b['id_alerta'] <=> (int) $a['id_alerta'];
});
$avisosRecentes = array_slice($avisosRecentes, 0, 3);

$fotoPerfil = null;
if ($usuario && !empty($usuario['foto_perfil'])) {
    $infoFoto = @getimagesizefromstring($usuario['foto_perfil']);
    if ($infoFoto !== false && in_array($infoFoto['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        $fotoPerfil = 'data:' . $infoFoto['mime'] . ';base64,' . base64_encode($usuario['foto_perfil']);
    }
}
if ($usuario && isset($usuario['nome'])) {
    $_SESSION['nome'] = $usuario['nome'];
}

$paginas = ['inicio', 'setores', 'temperatura', 'ruido', 'qualidadear', 'alertas', 'configuracoes'];
if ($_SESSION['papel'] === 'admin') {
    $paginas[] = 'chatbot';
}
$pagina = $_GET['pagina'] ?? 'inicio';
$semLoader = ($_GET['sem_loader'] ?? null) === '1';

if (!in_array($pagina, $paginas, true)) {
    $pagina = 'inicio';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>YouWell - DashBoard</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;600&display=swap" rel="stylesheet">
    <link href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/sem-titulo.png" rel="icon">
    <link href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/css/styleP.css?v=20261202-alertas" rel="stylesheet">
    <link rel="stylesheet" href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/css/loader.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <?php if ($dadosGraficos !== null): ?>
    <script>
        // Dados reais iniciais dos gráficos; graficos.js atualiza a cada 10 minutos.
        window.dadosGraficosIniciais = <?= json_encode($dadosGraficos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <?php endif; ?>
    <script src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/graficos.js?v=3"></script>
    <script src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/menu.js?v=5"></script>
</head>

<body data-medicoes-url="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/controllers/buscar_medicoes.php" data-graficos-url="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/controllers/dados_graficos.php">
    <?php if (!$semLoader): ?>
        <div id="loader" role="status" aria-live="polite">
            <div class="loader-content">
                <div class="loader-emblem">
                    <span class="loader-ring" aria-hidden="true"></span>
                    <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/sem-titulo2.png" alt="" class="spinner-img">
                </div>
                <p class="loader-label">Preparando sua experiência<span class="loader-dots" aria-hidden="true"></span></p>
            </div>
        </div>
    <?php endif; ?>

    <header id="header">
        <div class="user">
            <button class="menu-toggle" type="button" aria-label="Esconder menu" aria-expanded="true">
                <i class="bi bi-layout-sidebar-inset"></i>
            </button>

            <div class="notificacoes">
                <button class="menu-toggle botao-alertas" type="button" aria-label="Abrir avisos recentes" aria-haspopup="dialog"
                    aria-expanded="false" aria-controls="painel-notificacoes">
                    <i class="bi bi-bell" aria-hidden="true"></i>
                    <?php if ($quantidadeAlertas > 0): ?>
                        <span class="contador-alertas" aria-label="<?= $quantidadeAlertas ?> alertas"><?= $quantidadeAlertas > 99 ? '99+' : $quantidadeAlertas ?></span>
                    <?php endif; ?>
                </button>
            </div>
            <div class="infos">
                <h1 class="nome"><?php echo htmlspecialchars((string) $_SESSION['nome'], ENT_QUOTES, 'UTF-8'); ?></h1>
                <span class="papel-usuario">
                    <?php echo htmlspecialchars($_SESSION['papel'], ENT_QUOTES, 'UTF-8'); ?>
                </span>
            </div>
            <?php if (!empty($fotoPerfil)): ?>
                <img src="<?php echo $fotoPerfil; ?>" class="perfil" alt="Foto do perfil">
            <?php else: ?>
                <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/pfp.png" class="perfil" alt="Sem foto de perfil">
            <?php endif; ?>
            <button class="menu-toggle botao-sair" type="button" aria-label="Sair da conta" title="Sair da conta"
                onclick="if (confirm('Deseja sair da conta?')) window.location.href='<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/sair/'">
                <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
            </button>
        </div>
        <div class="notificacoes-popup" id="painel-notificacoes" role="dialog" aria-label="Avisos recentes" hidden>
            <div class="notificacoes-cabecalho">
                <h2>Avisos recentes</h2>
                <a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/alertas/?sem_loader=1">Ver todos</a>
            </div>
            <?php if (!$avisosRecentes): ?>
                <p class="notificacoes-vazio">Nenhum aviso ativo no momento.</p>
            <?php else: ?>
                <div class="notificacoes-lista">
                    <?php foreach ($avisosRecentes as $aviso): ?>
                        <?php
                        $avisoCritico = $aviso['nivel'] === 'critico';
                        $instanteAviso = strtotime((string) $aviso['data_medicao']);
                        $dataAviso = $instanteAviso === false ? (string) $aviso['data_medicao'] : date('d/m/Y H:i', $instanteAviso);
                        ?>
                        <a class="notificacao-item <?= $avisoCritico ? 'notificacao-critica' : 'notificacao-instavel' ?>"
                            href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/alertas/?sem_loader=1">
                            <i class="bi <?= $avisoCritico ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill' ?>" aria-hidden="true"></i>
                            <span class="notificacao-conteudo">
                                <strong><?= htmlspecialchars($aviso['setor'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <span><?= htmlspecialchars($aviso['texto'], ENT_QUOTES, 'UTF-8') ?></span>
                                <time><?= htmlspecialchars($dataAviso, ENT_QUOTES, 'UTF-8') ?></time>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </header>

    <nav class="menu-lateral">
        <ul>
            <div class="Logo">
                <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/sem-titulo2.png" class="logo-menu">
                <h1 class="tituloY">You<span class="well">Well</span></h1>
            </div>
            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/inicio/?sem_loader=1" class="underline-desliza <?= $pagina === 'inicio' ? 'active' : '' ?>"><i class="bi bi-house-fill"></i>Início</a></li>

            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/setores/?sem_loader=1" class="underline-desliza <?= $pagina === 'setores' ? 'active' : '' ?>"><i class="bi bi-building""></i>Setores</a></li>

            <div class=" diviM"></div>

            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/temperatura/?sem_loader=1" class="underline-desliza <?= $pagina === 'temperatura' ? 'active' : '' ?>"><i class="bi bi-thermometer"></i>Temperatura</a></li>

            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/ruido/?sem_loader=1" class="underline-desliza <?= $pagina === 'ruido' ? 'active' : '' ?>"><i class="bi bi-volume-up-fill"></i>Ruído</a></li>

            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/qualidadear/?sem_loader=1" class="underline-desliza <?= $pagina === 'qualidadear' ? 'active' : '' ?>"><i class="bi bi-wind"></i>Qualidade do Ar</a></li>

            <div class="diviM"></div>

            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/alertas/?sem_loader=1" class="underline-desliza <?= $pagina === 'alertas' ? 'active' : '' ?>"><i class="bi bi-exclamation-circle-fill"></i>Alertas</a></li>

            <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/configuracoes/?sem_loader=1" class="underline-desliza <?= $pagina === 'configuracoes' ? 'active' : '' ?>"><i class="bi bi-gear-fill"></i>Configurações</a></li>

            <?php if ($_SESSION['papel'] === 'admin'): ?>
                <li><a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/chatbot/?sem_loader=1" class="underline-desliza <?= $pagina === 'chatbot' ? 'active' : '' ?>"><i class="bi bi-chat-dots-fill"></i>Beea</a></li>
            <?php endif; ?>
        </ul>
    </nav>

    <!-- Conteúdo Principal -->
    <div class="conteudo">
        <?php if ($pagina === 'inicio'): ?>
            <h1 class="TextoBoas">Olá,<span class="nomeUser"><?php echo htmlspecialchars((string) $_SESSION['nome'], ENT_QUOTES, 'UTF-8'); ?></span>!</h1>
            <h1 class="TextoOla">Vigie as médias de todos os setores em gráfico da empresa</h1>
        <?php elseif ($pagina === 'temperatura'): ?>
            <h1 class="TextoBoas">Temperatura</h1>
            <h1 class="TextoOla">Acompanhe a temperatura dos setores</h1>
        <?php elseif ($pagina === 'setores'): ?>
            <h1 class="TextoBoas">Setores</h1>
            <h1 class="TextoOla">Consulte os setores da empresa</h1>
        <?php elseif ($pagina === 'ruido'): ?>
            <h1 class="TextoBoas">Ruído</h1>
            <h1 class="TextoOla">Acompanhe o nível de ruído dos setores</h1>
        <?php elseif ($pagina === 'qualidadear'): ?>
            <h1 class="TextoBoas">Qualidade do Ar</h1>
            <h1 class="TextoOla">Acompanhe o nível do ar dos setores</h1>
        <?php elseif ($pagina === 'configuracoes'): ?>
            <h1 class="TextoBoas">Configurações</h1>
        <?php elseif ($pagina === 'chatbot' && $_SESSION['papel'] === 'admin'): ?>
            <div class="chatbot-page">
                <div class="chat-shell">
                    <div class="chat-header">
                        <div class="avatar-wrap">
                            <img id="header-avatar" src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/Chatbot/img/beea-pagini.png" alt="Beea" class="header-avatar">
                            <span class="online-indicator"></span>
                        </div>
                        <div class="bot-details">
                            <h1 id="header-name" class="bot-name">Beea</h1>
                            <p class="bot-status"><span class="online-dot"></span><span>Online</span></p>
                        </div>
                    </div>
                    <div id="chat-messages" class="chat-messages" aria-live="polite"></div>
                    <div id="typing-indicator" class="typing-indicator is-hidden">
                        <div class="message-row">
                            <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/Chatbot/img/beea-pagini.png" class="bot-avatar" alt="">
                            <div class="typing-content">
                                <div class="typing-bubble" aria-label="Beea está digitando">
                                    <span class="typing-dot"></span><span class="typing-dot"></span><span class="typing-dot"></span>
                                </div>
                                <p id="typing-hint" class="typing-hint is-hidden"></p>
                            </div>
                        </div>
                    </div>
                    <div class="composer">
                        <form id="chat-form" class="composer-form">
                            <input type="text" id="user-input" class="message-input" maxlength="5000" placeholder="Digite sua mensagem..." autocomplete="off">
                            <button id="send-button" type="submit" class="send-button" aria-label="Enviar mensagem">
                                <i class="bi bi-send-fill" aria-hidden="true"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="linhaflex">
                <div class="coluna">
                    <h1 class="TextoBoas">Alertas</h1>
                    <h1 class="TextoOla">Confira os alertas dos setores e baixe o relatório dos últimos 30 dias em PDF</h1>
                </div>
                <button class="relatorio" type="button" data-relatorio-url="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/controllers/relatorio_alertas.php">
                    <i class="bi bi-download" aria-hidden="true"></i>
                    <span>Baixar Relatório</span>
                </button>
            </div>
        <?php endif; ?>

        <?php if ($pagina !== 'chatbot'): ?>
        <!-- Página início -->
        <?php if ($pagina === 'inicio'): ?>
            <div class="containerj2">
                <a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/temperatura/">
                    <div class="janelinha2">
                        <div class="janelinhaW">
                            <div class="inicioIcons">
                                <i class="bi bi-thermometer iconIM"></i>
                                <span class="outro">Temperatura média</span>
                            </div>
                            <div class="divi"></div>
                            <h1 class="info3">Temperatura geral: <span class="valores" data-resumo="temperatura"><?= htmlspecialchars($temperaturaGeral, ENT_QUOTES, 'UTF-8') ?></span></h1>
                        </div>
                    </div>
                </a>
                <a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/ruido/">
                    <div class="janelinha2">
                        <div class="janelinhaW">
                            <div class="inicioIcons">
                                <i class="bi bi-volume-up-fill iconIM"></i>
                                <span class="outro">Ruído médio</span>
                            </div>
                            <div class="divi"></div>
                            <h1 class="info3">Ruído geral: <span class="valores" data-resumo="ruido"><?= htmlspecialchars($ruidoGeral, ENT_QUOTES, 'UTF-8') ?></span></h1>
                        </div>
                    </div>
                </a>
                <a href="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/dashboard/qualidadear/">
                    <div class="janelinha2">
                        <div class="janelinhaW">
                            <div class="inicioIcons">
                                <i class="bi bi-wind iconIM"></i>
                                <span class="outro">Média do ar</span>
                            </div>
                            <div class="divi"></div>
                            <h1 class="info3">Qualidade geral: <span class="valores" data-resumo="qualidade_ar"><?= htmlspecialchars($qualidadeArGeral, ENT_QUOTES, 'UTF-8') ?></span></h1>
                        </div>
                    </div>
                </a>
            </div>
            <!-- Gráfico -->
            <div class="graficos">
                <div class="graficoArea">
                    <div class="col-md-12">
                        <div class="card p-3">
                            <canvas id="area" data-grafico="inicio-area"></canvas>
                        </div>
                    </div>
                </div>

                <div class="graficoPizza">
                    <div class="col-md-6">
                        <div class="row g-4">
                            <div class="card p-3">
                                <canvas id="pizza" data-grafico="inicio-pizza"></canvas>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Página setores -->
            <?php elseif ($pagina === 'setores'): ?>
                <div class="containerj">
                    <?php foreach ($setores as $setor): ?>
                        <div class="janelinha2">
                            <div class="janelinha" data-setor-id="<?= (int) $setor['id_setor'] ?>">
                                <div class="containerQIIO">
                                    <div class="quadradoIcon">
                                        <i class="bi bi-building iconS"></i>
                                    </div>
                                    <span class="outro"><?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <div class="divi"></div>
                                <div class="quadradoInfo">
                                    <h1 class="textoInfom">Temperatura:</h1>
                                    <h1 class="textoInfomD" data-medicao="temperatura"><?= $setor['temperatura'] !== null ? htmlspecialchars($setor['temperatura'], ENT_QUOTES, 'UTF-8') . 'º' : 'Aguardando' ?></h1>
                                </div>
                                <div class="quadradoInfo">
                                    <h1 class="textoInfom">Ruído:</h1>
                                    <h1 class="textoInfomD" data-medicao="ruido"><?= $setor['ruido'] !== null ? htmlspecialchars($setor['ruido'], ENT_QUOTES, 'UTF-8') . ' db' : 'Aguardando' ?></h1>
                                </div>
                                <div class="quadradoInfo">
                                    <h1 class="textoInfom">Ar:</h1>
                                    <h1 class="textoInfomD" data-medicao="qualidade_ar"><?= $setor['qualidade_ar'] !== null ? htmlspecialchars($setor['qualidade_ar'], ENT_QUOTES, 'UTF-8') : 'Aguardando' ?></h1>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (count($setores) === 0): ?>
                        <p class="aparencia-descricao">Nenhum setor cadastrado ainda.</p>
                    <?php endif; ?>
                </div>
            <?php elseif (isset($sensoresPorPagina[$pagina])): ?>
                <?php $sensorPagina = $sensoresPorPagina[$pagina]; ?>
                <div class="colunaG">
                    <?php foreach ($setores as $indiceSetor => $setor): ?>
                        <?php if ($indiceSetor > 0): ?>
                            <div class="linha"></div>
                        <?php endif; ?>
                        <h1 class="tituloSetor"><?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?></h1>
                        <div class="graficos">
                            <div class="graficoArea">
                                <div class="col-md-12">
                                    <div class="card p-3">
                                        <canvas id="area-setor-<?= (int) $setor['id_setor'] ?>" data-grafico="sensor-area" data-setor-id="<?= (int) $setor['id_setor'] ?>" data-sensor="<?= htmlspecialchars($sensorPagina, ENT_QUOTES, 'UTF-8') ?>"></canvas>
                                    </div>
                                </div>
                            </div>

                            <div class="graficoPizza">
                                <div class="col-md-6">
                                    <div class="row g-4">
                                        <div class="card p-3">
                                            <canvas id="pizza-setor-<?= (int) $setor['id_setor'] ?>" data-grafico="sensor-pizza" data-setor-id="<?= (int) $setor['id_setor'] ?>" data-sensor="<?= htmlspecialchars($sensorPagina, ENT_QUOTES, 'UTF-8') ?>"></canvas>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (count($setores) === 0): ?>
                        <p class="aparencia-descricao">Nenhum setor cadastrado ainda.</p>
                    <?php endif; ?>
                </div>

            <?php elseif ($pagina === 'alertas') : ?>
                <?php foreach ($alertas as $alerta): ?>
                    <?php $alertaCritico = $alerta['nivel'] === 'critico'; ?>
                    <div class="<?= htmlspecialchars($alerta['classe'], ENT_QUOTES, 'UTF-8') ?> alerta-com-icone">
                        <i class="bi <?= $alertaCritico ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill' ?> alerta-icone" aria-hidden="true"></i>
                        <div class="alerta-conteudo">
                            <h1><?= htmlspecialchars($alerta['setor'], ENT_QUOTES, 'UTF-8') ?></h1>
                            <h1 class="deta"><?= htmlspecialchars($alerta['texto'], ENT_QUOTES, 'UTF-8') ?></h1>
                            <?php $horarioAlerta = strtotime((string) ($alerta['criado_em'] ?? '')); ?>
                            <?php if ($horarioAlerta): ?>
                                <p class="alerta-horario"><i class="bi bi-clock" aria-hidden="true"></i> Gerado em <?= date('d/m/Y', $horarioAlerta) ?> às <?= date('H:i:s', $horarioAlerta) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php if (count($alertas) === 0): ?>
                    <p class="aparencia-descricao">Nenhum aviso ativo no momento.</p>
                <?php endif; ?>
            <?php elseif ($pagina === 'configuracoes'): ?>
                <div class="config">
                    <div class="configdiv" role="tablist" aria-label="Opções de configurações">
                        <button class="optionsC1 <?= $abaAtiva === 'panel-informacoes' ? 'active' : '' ?>" id="tab-informacoes" type="button" role="tab"
                            aria-selected="<?= $abaAtiva === 'panel-informacoes' ? 'true' : 'false' ?>" aria-controls="panel-informacoes" data-config-tab="panel-informacoes"
                            tabindex="<?= $abaAtiva === 'panel-informacoes' ? '0' : '-1' ?>">
                            Informações salvas
                        </button>
                        <button class="optionsC3" id="tab-aparencia" type="button" role="tab"
                            aria-selected="false" aria-controls="panel-aparencia" data-config-tab="panel-aparencia" tabindex="-1">
                            Aparência
                        </button>
                        <button class="optionsC3 <?= $abaAtiva === 'panel-perfil' ? 'active' : '' ?>" id="tab-perfil" type="button" role="tab"
                            aria-selected="<?= $abaAtiva === 'panel-perfil' ? 'true' : 'false' ?>" aria-controls="panel-perfil" data-config-tab="panel-perfil"
                            tabindex="<?= $abaAtiva === 'panel-perfil' ? '0' : '-1' ?>">
                            Nome e foto de perfil
                        </button>
                        <button class="optionsC3 <?= $abaAtiva === 'panel-senha' ? 'active' : '' ?>" id="tab-senha" type="button" role="tab"
                            aria-selected="<?= $abaAtiva === 'panel-senha' ? 'true' : 'false' ?>" aria-controls="panel-senha" data-config-tab="panel-senha"
                            tabindex="<?= $abaAtiva === 'panel-senha' ? '0' : '-1' ?>">
                            Alterar senha
                        </button>
                        <button class="optionsC2 <?= $abaAtiva === 'panel-setores' ? 'active' : '' ?>" id="tab-setores" type="button" role="tab"
                            aria-selected="<?= $abaAtiva === 'panel-setores' ? 'true' : 'false' ?>" aria-controls="panel-setores" data-config-tab="panel-setores"
                            tabindex="<?= $abaAtiva === 'panel-setores' ? '0' : '-1' ?>">
                            Gerenciar Setores
                        </button>
                    </div>
                    <div class="windowMod" aria-live="polite">
                        <section class="config-panel" id="panel-informacoes" role="tabpanel"
                            aria-labelledby="tab-informacoes" <?= $abaAtiva === 'panel-informacoes' ? '' : 'hidden' ?>>
                            <h2>Informações salvas</h2>
                            <dl class="config-info">
                                <div>
                                    <dt>Nome</dt>
                                    <dd><?php echo htmlspecialchars((string) $_SESSION['nome'], ENT_QUOTES, 'UTF-8'); ?></dd>
                                </div>
                                <div>
                                    <dt>Tipo de conta</dt>
                                    <dd><?php echo htmlspecialchars((string) $_SESSION['papel'], ENT_QUOTES, 'UTF-8'); ?></dd>
                                </div>
                            </dl>
                        </section>
                        <section class="config-panel" id="panel-perfil" role="tabpanel"
                            aria-labelledby="tab-perfil" <?= $abaAtiva === 'panel-perfil' ? '' : 'hidden' ?>>
                            <h2>Nome e foto de perfil</h2>
                            <?php if ($mensagemPerfil !== ''): ?>
                                <p class="perfil-mensagem <?= $tipoMensagemPerfil === 'sucesso' ? 'sucesso' : 'erro' ?>" role="status">
                                    <?= htmlspecialchars($mensagemPerfil, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            <?php endif; ?>
                            <div class="perfil-config">
                                <img src="<?php echo htmlspecialchars($fotoPerfil ?? ($basePath . '/public/assets/img/pfp.png'), ENT_QUOTES, 'UTF-8'); ?>"
                                    alt="Foto de perfil de <?php echo htmlspecialchars((string) $_SESSION['nome'], ENT_QUOTES, 'UTF-8'); ?>">
                                <div>
                                    <h3><?php echo htmlspecialchars((string) $_SESSION['nome'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                    <p>Altere o nome ou escolha uma nova foto para sua conta.</p>
                                </div>
                            </div>
                            <form class="perfil-form" method="post" enctype="multipart/form-data">
                                <input type="hidden" name="acao" value="atualizar_perfil">
                                <input type="hidden" name="token_configuracoes"
                                    value="<?= htmlspecialchars($_SESSION['token_configuracoes'], ENT_QUOTES, 'UTF-8') ?>">
                                <label for="nome-perfil">Nome</label>
                                <input id="nome-perfil" name="nome" type="text" maxlength="255" required
                                    value="<?= htmlspecialchars($nomePerfilFormulario, ENT_QUOTES, 'UTF-8') ?>">
                                <label for="foto-perfil">Foto de perfil <span>(opcional, JPG, PNG ou WEBP)</span></label>
                                <input id="foto-perfil" class="perfil-file-input" type="file"
                                    accept="image/jpeg,image/png,image/webp" aria-describedby="nome-arquivo-perfil">
                                <div class="perfil-file-picker">
                                    <label class="perfil-file-botao" for="foto-perfil">
                                        <i class="bi bi-image" aria-hidden="true"></i>
                                        Escolher foto
                                    </label>
                                    <span id="nome-arquivo-perfil" class="perfil-file-nome" aria-live="polite">
                                        Nenhuma imagem selecionada
                                    </span>
                                </div>
                                <input id="foto-perfil-cropada" name="foto_perfil_cropada" type="hidden">
                                <div id="crop-modal-perfil" class="crop-modal perfil-crop-modal" style="display: none;"
                                    role="dialog" aria-modal="true" aria-labelledby="crop-titulo-perfil">
                                    <div class="crop-modal-content">
                                        <h3 id="crop-titulo-perfil">Ajustar foto de perfil</h3>
                                        <div class="cropper-box">
                                            <img id="crop-imagem-perfil" src="" alt="Prévia para ajustar a foto de perfil">
                                        </div>
                                        <div class="crop-actions">
                                            <button class="perfil-salvar2" id="confirmar-recorte-perfil" type="button">Usar esta foto</button>
                                            <button class="perfil-cancelar" id="cancelar-recorte-perfil" type="button">Cancelar</button>
                                        </div>
                                    </div>
                                </div>
                                <button class="perfil-salvar" type="submit"><i class="bi bi-check-circle-fill"></i>Salvar alterações</button>
                            </form>
                        </section>
                        <section class="config-panel" id="panel-senha" role="tabpanel"
                            aria-labelledby="tab-senha" <?= $abaAtiva === 'panel-senha' ? '' : 'hidden' ?>>
                            <h2>Alterar senha</h2>
                            <?php if ($mensagemSenha !== ''): ?>
                                <p class="perfil-mensagem <?= $tipoMensagemSenha === 'sucesso' ? 'sucesso' : 'erro' ?>" role="status">
                                    <?= htmlspecialchars($mensagemSenha, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            <?php endif; ?>
                            <p class="aparencia-descricao">
                                A nova senha deve ter pelo menos 8 caracteres, uma letra maiúscula e um caractere especial (ex.: @, #, !).
                            </p>
                            <form class="perfil-form" method="post" autocomplete="off">
                                <input type="hidden" name="acao" value="alterar_senha">
                                <input type="hidden" name="token_configuracoes"
                                    value="<?= htmlspecialchars($_SESSION['token_configuracoes'], ENT_QUOTES, 'UTF-8') ?>">
                                <label for="senha-atual">Senha atual</label>
                                <input id="senha-atual" name="senha_atual" type="password" required autocomplete="current-password">
                                <label for="nova-senha">Nova senha</label>
                                <input id="nova-senha" name="nova_senha" type="password" required minlength="8" maxlength="72" autocomplete="new-password">
                                <label for="confirmar-nova-senha">Confirmar nova senha</label>
                                <input id="confirmar-nova-senha" name="confirmar_nova_senha" type="password" required minlength="8" maxlength="72" autocomplete="new-password">
                                <button class="perfil-salvar" type="submit"><i class="bi bi-shield-lock-fill"></i>Alterar senha</button>
                            </form>
                        </section>
                        <section class="config-panel" id="panel-aparencia" role="tabpanel"
                            aria-labelledby="tab-aparencia" hidden>
                            <h2>Aparência</h2>
                            <p class="aparencia-descricao">Escolha como o painel deve ser exibido.</p>
                            <fieldset class="tema-opcoes" aria-label="Tema do painel">
                                <label class="tema-opcao">
                                    <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/icon-normal.png" class="img-theme">
                                    <input type="radio" name="tema-painel" value="light">
                                    <span><i class="bi bi-sun-fill" aria-hidden="true"></i> Claro</span>
                                </label>
                                <label class="tema-opcao">
                                    <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/icon-night.png" class="img-theme">
                                    <input type="radio" name="tema-painel" value="dark">
                                    <span><i class="bi bi-moon-stars-fill" aria-hidden="true"></i> Escuro</span>
                                </label>
                                <label class="tema-opcao">
                                    <img src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/img/icon-system.png" class="img-theme">
                                    <input type="radio" name="tema-painel" value="system">
                                    <span><i class="bi bi-display" aria-hidden="true"></i> Sistema</span>
                                </label>
                            </fieldset>
                        </section>
                        <section class="config-panel" id="panel-setores" role="tabpanel"
                            aria-labelledby="tab-setores" <?= $abaAtiva === 'panel-setores' ? '' : 'hidden' ?>>
                            <h2>Gerenciar Setores</h2>
                            <p class="aparencia-descricao">Visualize os setores cadastrados, exclua os que desejar ou cadastre um novo setor.</p>
                            <?php if ($mensagemSetor !== ''): ?>
                                <p class="perfil-mensagem <?= $tipoMensagemSetor === 'sucesso' ? 'sucesso' : 'erro' ?>" role="status">
                                    <?= htmlspecialchars($mensagemSetor, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            <?php endif; ?>
                            <?php if ($tokenDispositivo !== null): ?>
                                <div class="alerta-sucesso" role="status">
                                    Token do ESP32 (copie agora; ele não será exibido novamente):
                                    <code><?= htmlspecialchars($tokenDispositivo, ENT_QUOTES, 'UTF-8') ?></code>
                                </div>
                            <?php endif; ?>

                            <div class="gerenciador-setores">
                                <!-- Lista de setores existentes criados pelo usuário -->
                                <div class="bloco-setores-existentes">
                                    <h3 class="subtitulo-painel-setores">
                                        <i class="bi bi-buildings" aria-hidden="true"></i> Setores Cadastrados (<?= count($setores) ?>)
                                    </h3>
                                    <?php if (!empty($setores)): ?>
                                        <div class="lista-setores-config">
                                            <?php foreach ($setores as $setor): ?>
                                                <div class="card-setor-item">
                                                    <div class="card-setor-info">
                                                        <span class="card-setor-badge"><i class="bi bi-building"></i></span>
                                                        <span class="card-setor-nome"><?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?><small>Responsável: <?= htmlspecialchars($setor['responsavel'] ?? $setor['gerente'], ENT_QUOTES, 'UTF-8') ?></small></span>
                                                    </div>
                                                    <?php if ($podeCriarSetores): ?>
                                                    <button type="button" class="btn-excluir-setor btn-editar-setor" data-editar-setor="editar-setor-<?= (int) $setor['id_setor'] ?>" aria-expanded="false" aria-controls="editar-setor-<?= (int) $setor['id_setor'] ?>" title="Editar <?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                                        <i class="bi bi-pencil-square" aria-hidden="true"></i>
                                                        <span>Editar</span>
                                                    </button>
                                                    <form method="post" class="form-excluir-setor" onsubmit="return confirm('Deseja realmente excluir o setor &quot;<?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?>&quot;? Todas as leituras associadas a ele serão apagadas permanentemente.');">
                                                        <input type="hidden" name="acao" value="excluir_setor">
                                                        <input type="hidden" name="id_setor" value="<?= (int) $setor['id_setor'] ?>">
                                                        <button type="submit" class="btn-excluir-setor" title="Excluir <?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                                            <i class="bi bi-trash3-fill" aria-hidden="true"></i>
                                                            <span>Excluir</span>
                                                        </button>
                                                    </form>
                                                    <form method="post" class="setor-form form-editar-setor" id="editar-setor-<?= (int) $setor['id_setor'] ?>" hidden>
                                                        <input type="hidden" name="acao" value="editar_setor">
                                                        <input type="hidden" name="token_configuracoes" value="<?= htmlspecialchars($_SESSION['token_configuracoes'], ENT_QUOTES, 'UTF-8') ?>">
                                                        <input type="hidden" name="id_setor" value="<?= (int) $setor['id_setor'] ?>">
                                                        <label for="nome-setor-<?= (int) $setor['id_setor'] ?>">Nome do setor</label>
                                                        <input id="nome-setor-<?= (int) $setor['id_setor'] ?>" name="nome_setor" type="text" maxlength="255" value="<?= htmlspecialchars($setor['nome'], ENT_QUOTES, 'UTF-8') ?>" required>
                                                        <label for="gerente-setor-<?= (int) $setor['id_setor'] ?>">Gerente responsável</label>
                                                        <select id="gerente-setor-<?= (int) $setor['id_setor'] ?>" name="id_gerente" required>
                                                            <?php if (!in_array((int) ($setor['id_usuario'] ?? 0), array_map('intval', array_column($gerentes, 'id_usuario')), true)): ?>
                                                                <option value="" selected disabled>Selecione um gerente</option>
                                                            <?php endif; ?>
                                                            <?php foreach ($gerentes as $gerente): ?>
                                                                <option value="<?= (int) $gerente['id_usuario'] ?>" <?= (int) $gerente['id_usuario'] === (int) ($setor['id_usuario'] ?? 0) ? 'selected' : '' ?>><?= (int) $gerente['id_usuario'] ?> - <?= htmlspecialchars($gerente['nome'], ENT_QUOTES, 'UTF-8') ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" class="perfil-salvar2">Salvar alterações</button>
                                                    </form>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="alerta-sem-setores">
                                            <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
                                            <span>Você ainda não possui nenhum setor cadastrado. Crie o seu primeiro setor abaixo!</span>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <?php if ($podeCriarSetores): ?>
                                    <div class="divisor-config-setores"></div>

                                    <!-- Formulário para criar novo setor -->
                                    <div class="bloco-setores-existentes">
                                        <h3 class="subtitulo-painel-setores">
                                            <i class="bi bi-people-fill" aria-hidden="true"></i> Gerentes Cadastrados (<?= count($gerentes) ?>)
                                        </h3>
                                        <?php if ($mensagemGerente !== ''): ?><p class="perfil-mensagem <?= $tipoMensagemGerente === 'sucesso' ? 'sucesso' : 'erro' ?>" role="status"><?= htmlspecialchars($mensagemGerente, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                                        <?php if (!empty($gerentes)): ?>
                                            <div class="lista-setores-config">
                                                <?php foreach ($gerentes as $gerente): ?>
                                                    <?php $idG = (int) $gerente['id_usuario']; $temSetores = (int) $gerente['total_setores'] > 0; ?>
                                                    <div class="card-setor-item">
                                                        <div class="card-setor-info">
                                                            <span class="card-setor-badge"><i class="bi bi-person-fill"></i></span>
                                                            <span class="card-setor-nome"><?= $idG ?> - <?= htmlspecialchars($gerente['nome'], ENT_QUOTES, 'UTF-8') ?><small>Setores: <?= $temSetores ? htmlspecialchars((string) $gerente['setores'], ENT_QUOTES, 'UTF-8') : 'nenhum' ?></small></span>
                                                        </div>
                                                        <button type="button" class="btn-excluir-setor btn-editar-setor" data-editar-setor="editar-gerente-<?= $idG ?>" aria-expanded="false" aria-controls="editar-gerente-<?= $idG ?>">
                                                            <i class="bi bi-pencil-square" aria-hidden="true"></i>
                                                            <span>Editar</span>
                                                        </button>
                                                        <form method="post" class="form-excluir-setor"
                                                            data-bloqueado="<?= $temSetores ? '1' : '0' ?>"
                                                            data-confirmar="<?= htmlspecialchars('Deseja realmente excluir o gerente "' . $gerente['nome'] . '"? A conta será apagada permanentemente.', ENT_QUOTES, 'UTF-8') ?>"
                                                            onsubmit="if (this.dataset.bloqueado === '1') { alert('Este gerente ainda é responsável por setores. Troque o gerente desses setores antes de excluí-lo.'); return false; } return confirm(this.dataset.confirmar);">
                                                            <input type="hidden" name="acao" value="excluir_gerente">
                                                            <input type="hidden" name="token_configuracoes" value="<?= htmlspecialchars($_SESSION['token_configuracoes'], ENT_QUOTES, 'UTF-8') ?>">
                                                            <input type="hidden" name="id_gerente" value="<?= $idG ?>">
                                                            <button type="submit" class="btn-excluir-setor" title="Excluir <?= htmlspecialchars($gerente['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                                                <i class="bi bi-trash3-fill" aria-hidden="true"></i>
                                                                <span>Excluir</span>
                                                            </button>
                                                        </form>
                                                        <form method="post" class="setor-form form-editar-setor" id="editar-gerente-<?= $idG ?>" hidden>
                                                            <input type="hidden" name="acao" value="renomear_gerente">
                                                            <input type="hidden" name="token_configuracoes" value="<?= htmlspecialchars($_SESSION['token_configuracoes'], ENT_QUOTES, 'UTF-8') ?>">
                                                            <input type="hidden" name="id_gerente" value="<?= $idG ?>">
                                                            <label for="nome-gerente-<?= $idG ?>">Nome do gerente</label>
                                                            <input id="nome-gerente-<?= $idG ?>" name="nome_gerente" type="text" maxlength="255" value="<?= htmlspecialchars($gerente['nome'], ENT_QUOTES, 'UTF-8') ?>" required>
                                                            <button type="submit" class="perfil-salvar2">Salvar nome</button>
                                                        </form>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <div class="alerta-sem-setores">
                                                <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
                                                <span>Nenhum gerente cadastrado ainda.</span>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="divisor-config-setores"></div>

                                    <div class="bloco-novo-setor">
                                        <h3 class="subtitulo-painel-setores"><i class="bi bi-person-plus-fill"></i> Cadastrar gerente</h3>
                                        <form class="setor-form" method="post"><input type="hidden" name="acao" value="criar_gerente"><label for="nome-gerente">Nome do gerente</label><input id="nome-gerente" name="nome_gerente" type="text" maxlength="255" required><label for="senha-gerente">Senha</label><input id="senha-gerente" name="senha_gerente" type="password" minlength="8" required><label for="setor-gerente">Setor do gerente</label><select id="setor-gerente" name="setor_gerente">
                                                <option value="">Nenhum setor por enquanto</option><?php foreach ($setoresDisponiveis as $setorDisponivel): ?><option value="<?= (int) $setorDisponivel['id_setor'] ?>" <?= $setorGerenteFormulario === (string) $setorDisponivel['id_setor'] ? 'selected' : '' ?>><?= htmlspecialchars($setorDisponivel['nome'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                                            </select><button type="submit" class="perfil-salvar2">Criar conta do gerente</button></form>
                                        <div class="divisor-config-setores"></div>
                                        <h3 class="subtitulo-painel-setores">
                                            <i class="bi bi-plus-square-fill" aria-hidden="true"></i> Cadastrar Novo Setor
                                        </h3>
                                        <form class="setor-form" method="post">
                                            <input type="hidden" name="acao" value="criar_setor">
                                            <label for="nome-setor">Nome do setor</label>
                                            <input id="nome-setor" name="nome_setor" type="text" maxlength="255"
                                                placeholder="Ex.: Produção, Laboratório, Estoque..." autocomplete="off" value="<?= htmlspecialchars($nomeSetorFormulario, ENT_QUOTES, 'UTF-8') ?>" required>
                                            <label for="gerente-setor">ID do gerente responsável</label>
                                            <input id="gerente-setor" name="id_gerente" list="gerentes-disponiveis" type="text" placeholder="Ex.: 3 - Yago" value="<?= $idGerenteFormulario > 0 ? (int) $idGerenteFormulario : '' ?>" required>
                                            <datalist id="gerentes-disponiveis"><?php foreach ($gerentes as $gerente): ?><option value="<?= (int) $gerente['id_usuario'] ?> - <?= htmlspecialchars($gerente['nome'], ENT_QUOTES, 'UTF-8') ?>"></option><?php endforeach; ?></datalist>
                                            <small id="nome-gerente-setor" aria-live="polite"></small>
                                            <button type="submit" class="perfil-salvar">
                                                <i class="bi bi-plus-circle-fill" aria-hidden="true"></i>
                                                Criar setor
                                            </button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <p class="aparencia-descricao">A criação de setores está disponível somente para administradores.</p>
                                <?php endif; ?>
                            </div>
                        </section>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

            </div>
    </div>

    <script src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/loader.js"></script>
    <script src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/scriptLC.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.js"></script>
    <?php if ($pagina === 'alertas'): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
    <script src="<?= htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8') ?>/public/assets/js/relatorio.js?v=1"></script>
    <?php endif; ?>
    <?php if ($pagina === 'chatbot' && $_SESSION['papel'] === 'admin'): ?>
    <script>
        (() => {
            const chatEndpoint = <?= json_encode($basePath . '/Chatbot/chatbot-api.php', JSON_UNESCAPED_SLASHES) ?>;
            const botAvatar = <?= json_encode($basePath . '/Chatbot/img/beea-pagini.png', JSON_UNESCAPED_SLASHES) ?>;
            const greetingGif = <?= json_encode($basePath . '/Chatbot/img/beeawave.gif', JSON_UNESCAPED_SLASHES) ?>;
            const nomeConta = <?= json_encode((string) ($_SESSION['nome'] ?? ''), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const messages = document.getElementById('chat-messages');
            const form = document.getElementById('chat-form');
            const input = document.getElementById('user-input');
            const sendButton = document.getElementById('send-button');
            const typing = document.getElementById('typing-indicator');
            const history = [];
            let sending = false;

            const escapeHTML = (text) => text.replace(/[&<>'"]/g, char => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;'
            }[char]));

            const formatMessage = (text) => {
                let formatted = escapeHTML(text);
                formatted = formatted.replace(/\[color=(cyan|violet|emerald|amber|yellow)\]([\s\S]*?)\[\/color\]/gi,
                    (_, color, content) => `<span class="message-color message-color-${color.toLowerCase()}">${content}</span>`);
                formatted = formatted.replace(/\*\*([^*\n]+)\*\*/g, '<strong class="message-strong">$1</strong>');
                formatted = formatted.replace(/==([^=\n]+)==/g, '<mark class="message-highlight">$1</mark>');
                return formatted.replace(/\n/g, '<br>');
            };

            const scrollBottom = () => { messages.scrollTop = messages.scrollHeight; };

            const addInitialMessage = () => {
                const primeiroNome = nomeConta.trim().split(/\s+/)[0];
                const saudacao = primeiroNome
                    ? `Olá, ${escapeHTML(primeiroNome)}!`
                    : 'Olá!';
                messages.insertAdjacentHTML('beforeend', `
                    <div class="message-row fade-in-up">
                        <img src="${botAvatar}" class="bot-avatar" alt="">
                        <div class="message-bubble bot-bubble">
                            ${saudacao} Eu sou a Beea. Digite uma mensagem para conversar comigo!
                            <img src="${greetingGif}" alt="Beea acenando" class="greeting-gif" loading="eager">
                        </div>
                    </div>`);
                scrollBottom();
            };

            const addUserMessage = (text) => {
                messages.insertAdjacentHTML('beforeend', `
                    <div class="message-row user-message fade-in-up">
                        <div class="message-bubble user-bubble">${escapeHTML(text)}</div>
                    </div>`);
                scrollBottom();
            };

            const addBotStream = () => {
                messages.insertAdjacentHTML('beforeend', `
                    <div class="message-row fade-in-up">
                        <img src="${botAvatar}" class="bot-avatar" alt="">
                        <div class="message-bubble bot-bubble"></div>
                    </div>`);
                scrollBottom();
                return messages.lastElementChild.querySelector('.bot-bubble');
            };

            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                const text = input.value.trim();
                if (!text || sending) return;

                input.value = '';
                addUserMessage(text);
                typing.classList.remove('is-hidden');
                sending = true;
                input.disabled = true;
                sendButton.disabled = true;

                try {
                    const payload = [...history.slice(-10), { role: 'user', text }];
                    const response = await fetch(chatEndpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/x-ndjson' },
                        credentials: 'same-origin',
                        body: JSON.stringify({ messages: payload, stream: true })
                    });
                    if (!response.ok) {
                        const error = await response.json().catch(() => null);
                        throw new Error(error?.error || `Falha ao conectar ao chat (${response.status}).`);
                    }
                    if (!response.body) throw new Error('O navegador não conseguiu receber a resposta em fluxo.');

                    const reader = response.body.getReader();
                    const decoder = new TextDecoder();
                    let buffer = '';
                    let reply = '';
                    let replyElement = null;

                    while (true) {
                        const { value, done } = await reader.read();
                        buffer += decoder.decode(value, { stream: !done });
                        let newline = buffer.indexOf('\n');
                        while (newline !== -1) {
                            const line = buffer.slice(0, newline).trim();
                            buffer = buffer.slice(newline + 1);
                            if (line) {
                                const eventData = JSON.parse(line);
                                if (eventData.error) throw new Error(eventData.error);
                                if (typeof eventData.text === 'string') {
                                    reply += eventData.text;
                                    if (!replyElement) { typing.classList.add('is-hidden'); replyElement = addBotStream(); }
                                    replyElement.innerHTML = formatMessage(reply);
                                    scrollBottom();
                                }
                            }
                            newline = buffer.indexOf('\n');
                        }
                        if (done) break;
                    }
                    if (!reply.trim()) throw new Error('A Beea não retornou uma resposta.');
                    replyElement.innerHTML = formatMessage(reply);
                    history.push({ role: 'user', text }, { role: 'assistant', text: reply });
                } catch (error) {
                    console.error(error);
                    const bubble = addBotStream();
                    bubble.textContent = error.message || 'Não consegui responder agora. Tente novamente.';
                } finally {
                    typing.classList.add('is-hidden');
                    sending = false;
                    input.disabled = false;
                    sendButton.disabled = false;
                    input.focus();
                }
            });

            addInitialMessage();
        })();
    </script>
    <?php endif; ?>
    <script>
        const gerentesPorId = <?= json_encode(array_column($gerentes ?? [], 'nome', 'id_usuario'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const campoIdGerente = document.getElementById('gerente-setor');
        const nomeGerenteSetor = document.getElementById('nome-gerente-setor');
        if (campoIdGerente && nomeGerenteSetor) {
            const atualizarNomeGerente = () => {
                const id = campoIdGerente.value.match(/^\s*(\d+)/)?.[1] || '';
                const nome = gerentesPorId[id];
                nomeGerenteSetor.textContent = nome ? 'Gerente encontrado: ' + nome : (campoIdGerente.value ? 'Nenhum gerente encontrado com este ID.' : '');
            };
            campoIdGerente.addEventListener('input', atualizarNomeGerente);
            atualizarNomeGerente();
        }

        // Botões "Editar" de setores e gerentes: abrem/fecham o formulário do card.
        document.querySelectorAll('[data-editar-setor]').forEach((botao) => {
            const formulario = document.getElementById(botao.dataset.editarSetor);
            if (!formulario) return;
            botao.addEventListener('click', () => {
                const abrir = formulario.hidden;
                formulario.hidden = !abrir;
                botao.setAttribute('aria-expanded', abrir ? 'true' : 'false');
                if (abrir) formulario.querySelector('input[type="text"], select')?.focus();
            });
        });
    </script>
    <script>
        (() => {
            const url = document.body.dataset.medicoesUrl;
            const cardsSetor = document.querySelectorAll('.janelinha[data-setor-id]');
            if (!url || cardsSetor.length === 0) return;

            const formatarValor = (valor) => (
                valor === null || !Number.isFinite(Number(valor))
                    ? 'Aguardando'
                    : new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 }).format(Number(valor))
            );

            let atualizacaoEmAndamento = false;
            const atualizarMedicoes = async () => {
                if (atualizacaoEmAndamento || document.hidden) return;
                atualizacaoEmAndamento = true;

                try {
                    const resposta = await fetch(url, {
                        cache: 'no-store',
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' }
                    });
                    if (!resposta.ok) {
                        throw new Error(`Falha ao consultar medições (${resposta.status}).`);
                    }

                    const dados = await resposta.json();
                    if (!dados.success || !Array.isArray(dados.setores)) {
                        throw new Error(dados.mensagem || 'Resposta inválida ao consultar medições.');
                    }

                    const setoresPorId = new Map(
                        dados.setores.map((setor) => [String(setor.id_setor), setor])
                    );
                    const sensores = {
                        temperatura: 'º',
                        ruido: ' db',
                        qualidade_ar: ''
                    };

                    cardsSetor.forEach((card) => {
                        const setor = setoresPorId.get(card.dataset.setorId);
                        if (!setor) return;

                        Object.entries(sensores).forEach(([sensor, unidade]) => {
                            const elemento = card.querySelector(`[data-medicao="${sensor}"]`);
                            if (elemento) {
                                const valor = setor[sensor];
                                elemento.textContent = valor === null
                                    ? 'Aguardando'
                                    : formatarValor(valor) + unidade;
                            }
                        });
                    });
                } catch (erro) {
                    console.error('Não foi possível atualizar as medições automaticamente:', erro);
                } finally {
                    atualizacaoEmAndamento = false;
                }
            };

            atualizarMedicoes();
            window.setInterval(atualizarMedicoes, 5000);
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) atualizarMedicoes();
            });
        })();
    </script>
</body>

</html>