<?php
/**
 * dono/index.php - Painel do dono do sistema (só você usa).
 *
 * Aqui você cadastra os usuários do Balcon. Cada usuário novo ganha um banco de dados novo e vazio,
 * criado sozinho na hora em que você salva. Depois dá para trocar o nome, o usuário e a senha
 * (o banco continua o mesmo), dar uma validade (ex.: 7 dias de teste) e bloquear/desbloquear.
 *
 * Endereço: http://localhost/balcon/dono/   Login inicial: dono / dono123 (troque no botão "Minha senha").
 */

if (session_status() === PHP_SESSION_NONE) {
    session_name('BALCONDONO');
    $usandoHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $usandoHttps]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}
date_default_timezone_set('America/Sao_Paulo');
define('RAIZ_PROJETO', dirname(__DIR__));
require_once RAIZ_PROJETO . '/config/conexao.php';
require_once RAIZ_PROJETO . '/config/central.php';

function h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function ir(string $url): void { header('Location: ' . $url); exit; }
function aviso(string $tipo, string $texto): void { $_SESSION['aviso'] = [$tipo, $texto]; }
function token(): string
{
    if (empty($_SESSION['token'])) {
        $_SESSION['token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['token'];
}
function tokenOk(): bool { return hash_equals(token(), (string) ($_POST['token'] ?? '')); }

try {
    $pdo = conectarPainel();
} catch (Throwable $ex) {
    http_response_code(500);
    exit('<!DOCTYPE html><meta charset="UTF-8"><body style="font-family:sans-serif;max-width:640px;margin:60px auto">'
        . '<h1>Não foi possível conectar ao MySQL</h1><p>Confira se o MySQL está ligado no XAMPP e os dados em <code>config/conexao.php</code>.</p>'
        . (DB_MOSTRAR_ERROS ? '<pre>' . h($ex->getMessage()) . '</pre>' : '') . '</body>');
}

$acao = (string) ($_GET['acao'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$logado = !empty($_SESSION['dono']);
$erros = [];

// ===== Entrar e sair =====
if ($acao === 'sair' && $post && tokenOk()) {
    $_SESSION = [];
    session_regenerate_id(true);
    ir('index.php');
}

if (!$logado) {
    $erroLogin = '';
    if ($post) {
        $bloq = (int) ($_SESSION['bloq_ate'] ?? 0);
        $dono = $pdo->query('SELECT * FROM DONO WHERE ID = 1')->fetch();
        if ($bloq > time()) {
            $erroLogin = 'Muitas tentativas erradas. Aguarde ' . ($bloq - time()) . ' segundos.';
        } elseif (hash_equals((string) $dono['USUARIO'], mb_strtolower(trim((string) ($_POST['usuario'] ?? ''))))
            && password_verify((string) ($_POST['senha'] ?? ''), (string) $dono['SENHA_HASH'])) {
            session_regenerate_id(true);
            $_SESSION['dono'] = true;
            unset($_SESSION['erros_login'], $_SESSION['bloq_ate']);
            ir('index.php');
        } else {
            $_SESSION['erros_login'] = (int) ($_SESSION['erros_login'] ?? 0) + 1;
            if ($_SESSION['erros_login'] >= 5) {
                $_SESSION['erros_login'] = 0;
                $_SESSION['bloq_ate'] = time() + 60;
            }
            $erroLogin = 'Usuário ou senha incorretos.';
        }
    }
    $tela = 'login';
}

// ===== Ações (só logado) =====
$form = ['id' => 0, 'nome' => '', 'usuario' => '', 'banco' => '', 'validade' => '', 'senha' => ''];

if ($logado && $post && !tokenOk()) {
    aviso('erro', 'A página ficou aberta muito tempo. Tente de novo.');
    ir('index.php');
}

if ($logado && $acao === 'bloquear' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    $novo = (int) ($_POST['bloquear'] ?? 0) === 1 ? 1 : 0;
    $pdo->prepare('UPDATE USUARIOS_SISTEMA SET BLOQUEADO = :b WHERE ID = :id')->execute([':b' => $novo, ':id' => $id]);
    aviso('ok', $novo ? 'Usuário bloqueado. Os dados dele continuam guardados.' : 'Usuário desbloqueado.');
    ir('index.php');
}

if ($logado && $acao === 'excluir' && $post) {
    $u = buscarUsuarioSistemaPorId((int) ($_POST['id'] ?? 0));
    if ($u === null) {
        ir('index.php');
    }
    if (mb_strtolower(trim((string) ($_POST['confirmar'] ?? ''))) !== mb_strtolower($u['USUARIO'])) {
        $erros['confirmar'] = 'Digite o usuário exatamente como aparece acima para confirmar.';
        $excluir = $u;
        $tela = 'excluir';
    } else {
        try {
            excluirUsuarioEBanco($u);
            aviso('ok', 'Usuário "' . $u['USUARIO'] . '" e o banco "' . $u['BANCO'] . '" foram excluídos.');
        } catch (Throwable $ex) {
            aviso('erro', 'Não foi possível excluir. ' . (DB_MOSTRAR_ERROS ? $ex->getMessage() : ''));
        }
        ir('index.php');
    }
}

if ($logado && $acao === 'minha_senha' && $post) {
    $dono = $pdo->query('SELECT * FROM DONO WHERE ID = 1')->fetch();
    $atual = (string) ($_POST['atual'] ?? '');
    $nova  = (string) ($_POST['nova'] ?? '');
    $novoUsuario = mb_strtolower(trim((string) ($_POST['usuario'] ?? '')));
    if (!password_verify($atual, (string) $dono['SENHA_HASH'])) {
        $erros['atual'] = 'Senha atual errada.';
    }
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $novoUsuario)) {
        $erros['usuario'] = 'Use de 3 a 60 letras, números, ponto, traço ou _ (sem espaço).';
    }
    if ($nova !== '' && mb_strlen($nova) < 6) {
        $erros['nova'] = 'A senha nova precisa ter pelo menos 6 caracteres.';
    }
    if (!$erros) {
        $hash = $nova === '' ? $dono['SENHA_HASH'] : password_hash($nova, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE DONO SET USUARIO = :u, SENHA_HASH = :s WHERE ID = 1')->execute([':u' => $novoUsuario, ':s' => $hash]);
        aviso('ok', 'Seu login do painel foi atualizado.');
        ir('index.php');
    }
    $tela = 'minha_senha';
}

if ($logado && $acao === 'salvar' && $post) {
    $form = [
        'id'       => (int) ($_POST['id'] ?? 0),
        'nome'     => trim((string) ($_POST['nome'] ?? '')),
        'usuario'  => mb_strtolower(trim((string) ($_POST['usuario'] ?? ''))),
        'banco'    => trim((string) ($_POST['banco'] ?? '')),
        'validade' => trim((string) ($_POST['validade'] ?? '')),
        'senha'    => (string) ($_POST['senha'] ?? ''),
    ];
    $editando = $form['id'] > 0 ? buscarUsuarioSistemaPorId($form['id']) : null;
    if ($form['id'] > 0 && $editando === null) {
        aviso('erro', 'Usuário não encontrado.');
        ir('index.php');
    }

    if ($form['nome'] === '' || mb_strlen($form['nome']) > 120) {
        $erros['nome'] = 'Digite o nome (até 120 letras), para você saber de quem é.';
    }
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $form['usuario'])) {
        $erros['usuario'] = 'Use de 3 a 60 letras, números, ponto, traço ou _ (sem espaço e sem acento).';
    } else {
        $outro = buscarUsuarioSistema($form['usuario']);
        if ($outro !== null && (int) $outro['ID'] !== $form['id']) {
            $erros['usuario'] = 'Já existe um usuário com esse login.';
        }
    }
    if ($editando === null && mb_strlen($form['senha']) < 6) {
        $erros['senha'] = 'A senha precisa ter pelo menos 6 caracteres.';
    } elseif ($editando !== null && $form['senha'] !== '' && mb_strlen($form['senha']) < 6) {
        $erros['senha'] = 'A senha precisa ter pelo menos 6 caracteres.';
    }
    if ($form['validade'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $form['validade'])) {
        $erros['validade'] = 'Data inválida.';
    }

    $banco = $editando !== null ? $editando['BANCO'] : nomeDoBanco($form['banco'] !== '' ? $form['banco'] : $form['nome']);
    if ($editando === null && !isset($erros['nome'])) {
        if ($banco === '' || $banco === BANCO_PAINEL) {
            $erros['banco'] = 'Escolha outro nome para o banco.';
        } else {
            $st = $pdo->prepare('SELECT NOME FROM USUARIOS_SISTEMA WHERE BANCO = :b');
            $st->execute([':b' => $banco]);
            if ($dono = $st->fetchColumn()) {
                $erros['banco'] = 'O banco "' . $banco . '" já é do usuário ' . $dono . '. Escolha outro nome.';
            }
        }
    }

    if (!$erros) {
        try {
            if ($editando === null) {
                criarBancoDoUsuario($banco);
                $pdo->prepare('INSERT INTO USUARIOS_SISTEMA (NOME, USUARIO, SENHA_HASH, BANCO, VALIDADE, BLOQUEADO, CRIADO_EM)
                               VALUES (:n, :u, :s, :b, :v, 0, NOW())')
                    ->execute([':n' => $form['nome'], ':u' => $form['usuario'], ':s' => password_hash($form['senha'], PASSWORD_DEFAULT),
                               ':b' => $banco, ':v' => $form['validade'] === '' ? null : $form['validade']]);
                aviso('ok', 'Usuário criado. O banco "' . $banco . '" já está pronto para uso.');
            } else {
                $hash = $form['senha'] === '' ? $editando['SENHA_HASH'] : password_hash($form['senha'], PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE USUARIOS_SISTEMA SET NOME = :n, USUARIO = :u, SENHA_HASH = :s, VALIDADE = :v WHERE ID = :id')
                    ->execute([':n' => $form['nome'], ':u' => $form['usuario'], ':s' => $hash,
                               ':v' => $form['validade'] === '' ? null : $form['validade'], ':id' => $form['id']]);
                aviso('ok', 'Usuário atualizado. Ele continua usando o mesmo banco ("' . $banco . '").');
            }
            ir('index.php');
        } catch (InvalidArgumentException $ex) {
            $erros['banco'] = $ex->getMessage();
        } catch (Throwable $ex) {
            $erros['geral'] = 'Não foi possível criar o banco. ' . (DB_MOSTRAR_ERROS ? $ex->getMessage() : 'Confira se o usuário do MySQL pode criar bancos.');
        }
    }
    $form['banco'] = $editando !== null ? $editando['BANCO'] : $form['banco'];
    $tela = 'form';
}

if ($logado && !isset($tela)) {
    if ($acao === 'novo') {
        $tela = 'form';
    } elseif ($acao === 'editar') {
        $u = buscarUsuarioSistemaPorId((int) ($_GET['id'] ?? 0));
        if ($u === null) {
            ir('index.php');
        }
        $form = ['id' => (int) $u['ID'], 'nome' => $u['NOME'], 'usuario' => $u['USUARIO'], 'banco' => $u['BANCO'],
                 'validade' => (string) $u['VALIDADE'], 'senha' => ''];
        $tela = 'form';
    } elseif ($acao === 'minha_senha') {
        $tela = 'minha_senha';
    } elseif ($acao === 'excluir') {
        $excluir = buscarUsuarioSistemaPorId((int) ($_GET['id'] ?? 0));
        if ($excluir === null) {
            ir('index.php');
        }
        $tela = 'excluir';
    } else {
        $tela = 'lista';
        $usuarios = $pdo->query('SELECT * FROM USUARIOS_SISTEMA ORDER BY NOME')->fetchAll();
    }
}

$msg = $_SESSION['aviso'] ?? null;
unset($_SESSION['aviso']);

function situacao(array $u): array
{
    if ((int) $u['BLOQUEADO'] === 1) {
        return ['Bloqueado', 'vermelho'];
    }
    if (!empty($u['VALIDADE'])) {
        $dias = (int) floor((strtotime($u['VALIDADE']) - strtotime(date('Y-m-d'))) / 86400);
        if ($dias < 0) {
            return ['Vencido em ' . date('d/m/Y', strtotime($u['VALIDADE'])), 'vermelho'];
        }
        return [$dias === 0 ? 'Vence hoje' : 'Vence em ' . $dias . ($dias === 1 ? ' dia' : ' dias') . ' (' . date('d/m/Y', strtotime($u['VALIDADE'])) . ')', 'amarelo'];
    }
    return ['Ativo, sem validade', 'verde'];
}
function erro(array $erros, string $campo): string
{
    return isset($erros[$campo]) ? '<small class="erro">' . h($erros[$campo]) . '</small>' : '';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Painel do dono · Balcon</title>
<script>
    // Usa o mesmo tema escolhido no Balcon (fica salvo no navegador)
    try { if (localStorage.getItem('balcon-tema') === 'escuro') { document.documentElement.setAttribute('data-tema', 'escuro'); } } catch (e) { }
</script>
<style>
    :root { --fundo:#f3f4f6; --cartao:#fff; --texto:#1f2937; --suave:#6b7280; --borda:#dcdfe4; --cor:#2563eb; --verde:#2e7d4f; --amarelo:#a86b00; --vermelho:#b3261e; }
    * { box-sizing: border-box; }
    body { margin:0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background:var(--fundo); color:var(--texto); }
    header { background:#1f2937; color:#fff; border-bottom:1px solid #2b3544; padding:12px 20px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
    header strong { font-size:18px; }
    main { max-width:1000px; margin:24px auto; padding:0 16px; }
    .cartao { background:var(--cartao); border:1px solid var(--borda); border-radius:8px; padding:20px; margin-bottom:16px; }
    h1 { font-size:22px; margin:0 0 4px; } p.suave, .suave { color:var(--suave); }
    .botao { display:inline-block; border:1px solid var(--cor); background:var(--cor); color:#fff; padding:8px 14px; border-radius:6px; text-decoration:none; font-size:14px; cursor:pointer; font-family:inherit; }
    .botao.sec { background:var(--cartao); color:var(--cor); }
    .botao.peq { padding:5px 10px; font-size:13px; }
    .botao.perigo { background:var(--vermelho); border-color:var(--vermelho); color:#fff; }
    .botao.perigo-sec { background:var(--cartao); border-color:var(--vermelho); color:var(--vermelho); }
    .alerta-perigo { border-color:var(--vermelho); border-width:2px; }
    table { width:100%; border-collapse:collapse; font-size:14px; }
    th, td { text-align:left; padding:10px 8px; border-bottom:1px solid var(--borda); vertical-align:middle; }
    th { color:var(--suave); font-weight:600; font-size:13px; }
    .selo { padding:3px 8px; border-radius:4px; font-size:12px; font-weight:600; white-space:nowrap; }
    .verde { background:#e3f3e9; color:var(--verde); } .amarelo { background:#fdf0d5; color:var(--amarelo); } .vermelho { background:#fbe4e2; color:var(--vermelho); }
    label { display:block; font-weight:600; margin:14px 0 4px; font-size:14px; }
    input { width:100%; max-width:420px; padding:9px 10px; border:1px solid var(--borda); border-radius:8px; font-size:15px; font-family:inherit; }
    small.dica { display:block; color:var(--suave); margin-top:3px; } small.erro { display:block; color:var(--vermelho); margin-top:3px; }
    .aviso { padding:10px 14px; border-radius:8px; margin-bottom:16px; } .aviso.ok { background:#e3f3e9; color:var(--verde); } .aviso.erro { background:#fbe4e2; color:var(--vermelho); }
    .linha { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:6px; }
    .acoes { display:flex; gap:6px; flex-wrap:wrap; } form.inline { display:inline; }
    .login { max-width:380px; margin:80px auto; }
    .tabela-rolagem { overflow-x:auto; }
    input { background:var(--cartao); color:var(--texto); }
    .botao-tema { display:inline-flex; align-items:center; gap:6px; }
    .login-topo { position:fixed; top:16px; right:16px; }
    .login-topo .botao.sec { border-color:var(--borda); color:var(--texto); }
    /* Tema escuro */
    html[data-tema="escuro"] { color-scheme:dark; --fundo:#14171c; --cartao:#1b1f25; --texto:#e0e3e8; --suave:#9aa5b4; --borda:#2a323d; --cor:#3b82f6; --verde:#62b886; --amarelo:#e0ac4c; --vermelho:#e5806a; }
    html[data-tema="escuro"] header { background:#0f1318; border-bottom-color:#1f252d; }
    html[data-tema="escuro"] .botao.sec { color:#93c5fd; border-color:#2a3a55; }
    html[data-tema="escuro"] .verde, html[data-tema="escuro"] .aviso.ok { background:#1f3a2a; color:#8fd3aa; }
    html[data-tema="escuro"] .amarelo { background:#3d3118; color:#ecc47a; }
    html[data-tema="escuro"] .vermelho, html[data-tema="escuro"] .aviso.erro { background:#432520; color:#f0a593; }
    html[data-tema="escuro"] .botao.perigo-sec { border-color:#6a3a2f; }
    html[data-tema="escuro"] input::placeholder { color:#6f7e93; }
</style>
</head>
<body>
<?php if ($tela === 'login'): ?>
    <div class="login-topo"><button type="button" class="botao sec peq botao-tema" data-trocar-tema><span data-tema-texto>Tema escuro</span></button></div>
    <div class="cartao login">
        <h1>Painel do dono</h1>
        <p class="suave">Só você entra aqui. É onde você cria os usuários do Balcon.</p>
        <?php if ($erroLogin): ?><div class="aviso erro"><?= h($erroLogin) ?></div><?php endif; ?>
        <form method="post">
            <label for="usuario">Usuário</label>
            <input id="usuario" name="usuario" autocomplete="username" required autofocus>
            <label for="senha">Senha</label>
            <input id="senha" name="senha" type="password" autocomplete="current-password" required>
            <p><button class="botao" type="submit">Entrar</button></p>
        </form>
    </div>
<?php else: ?>
<header>
    <strong>Balcon · Painel do dono</strong>
    <div class="acoes">
        <button type="button" class="botao sec peq botao-tema" data-trocar-tema><span data-tema-texto>Tema escuro</span></button>
        <a class="botao sec peq" href="index.php">Usuários</a>
        <a class="botao sec peq" href="index.php?acao=minha_senha">Minha senha</a>
        <form class="inline" method="post" action="index.php?acao=sair"><input type="hidden" name="token" value="<?= h(token()) ?>"><button class="botao sec peq" type="submit">Sair</button></form>
    </div>
</header>
<main>
    <?php if ($msg): ?><div class="aviso <?= h($msg[0]) ?>"><?= h($msg[1]) ?></div><?php endif; ?>

    <?php if ($tela === 'lista'): ?>
        <div class="cartao">
            <div class="linha" style="justify-content:space-between">
                <div><h1>Usuários do Balcon</h1><p class="suave" style="margin:0">Cada usuário tem o próprio banco de dados. Endereço para eles entrarem: <strong><?= h((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\') . '/') ?></strong></p></div>
                <a class="botao" href="index.php?acao=novo">+ Novo usuário</a>
            </div>
        </div>
        <div class="cartao tabela-rolagem">
            <?php if (!$usuarios): ?>
                <p class="suave">Nenhum usuário ainda. Clique em <strong>+ Novo usuário</strong>.</p>
            <?php else: ?>
            <table>
                <thead><tr><th>Nome</th><th>Usuário</th><th>Banco</th><th>Situação</th><th>Último acesso</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($usuarios as $u): [$txt, $cor] = situacao($u); ?>
                    <tr>
                        <td><?= h($u['NOME']) ?></td>
                        <td><?= h($u['USUARIO']) ?></td>
                        <td class="suave"><?= h($u['BANCO']) ?></td>
                        <td><span class="selo <?= $cor ?>"><?= h($txt) ?></span></td>
                        <td class="suave"><?= $u['ULTIMO_ACESSO'] ? h(date('d/m/Y H:i', strtotime($u['ULTIMO_ACESSO']))) : 'Nunca entrou' ?></td>
                        <td>
                            <div class="acoes">
                                <a class="botao sec peq" href="index.php?acao=editar&amp;id=<?= (int) $u['ID'] ?>">Editar</a>
                                <form class="inline" method="post" action="index.php?acao=bloquear">
                                    <input type="hidden" name="token" value="<?= h(token()) ?>">
                                    <input type="hidden" name="id" value="<?= (int) $u['ID'] ?>">
                                    <input type="hidden" name="bloquear" value="<?= (int) $u['BLOQUEADO'] === 1 ? 0 : 1 ?>">
                                    <button class="botao sec peq" type="submit"><?= (int) $u['BLOQUEADO'] === 1 ? 'Desbloquear' : 'Bloquear' ?></button>
                                </form>
                                <a class="botao perigo-sec peq" href="index.php?acao=excluir&amp;id=<?= (int) $u['ID'] ?>">Excluir</a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

    <?php elseif ($tela === 'form'): $novo = $form['id'] === 0; ?>
        <div class="cartao">
            <h1><?= $novo ? 'Novo usuário' : 'Editar usuário' ?></h1>
            <p class="suave"><?= $novo ? 'Ao salvar, o sistema cria sozinho um banco de dados novo e vazio para este usuário.' : 'Pode trocar o nome, o usuário e a senha. O banco e os dados continuam os mesmos.' ?></p>
            <?php if (isset($erros['geral'])): ?><div class="aviso erro"><?= h($erros['geral']) ?></div><?php endif; ?>
            <form method="post" action="index.php?acao=salvar">
                <input type="hidden" name="token" value="<?= h(token()) ?>">
                <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">

                <label for="nome">Nome (para você saber de quem é)</label>
                <input id="nome" name="nome" value="<?= h($form['nome']) ?>" maxlength="120" required placeholder="Ex.: Loja da Maria">
                <?= erro($erros, 'nome') ?>

                <label for="banco">Nome do banco de dados</label>
                <?php if ($novo): ?>
                    <input id="banco" name="banco" value="<?= h($form['banco']) ?>" maxlength="50" placeholder="Se deixar vazio, usa o nome acima">
                    <small class="dica">Vai ficar assim: <strong id="previa"><?= h(nomeDoBanco($form['banco'] !== '' ? $form['banco'] : $form['nome']) ?: PREFIXO_BANCO . '...') ?></strong></small>
                <?php else: ?>
                    <input value="<?= h($form['banco']) ?>" disabled>
                    <small class="dica">O banco não muda, para o usuário não perder os dados.</small>
                <?php endif; ?>
                <?= erro($erros, 'banco') ?>

                <label for="usuario">Usuário (login)</label>
                <input id="usuario" name="usuario" value="<?= h($form['usuario']) ?>" maxlength="60" required autocomplete="off" placeholder="Ex.: maria">
                <small class="dica">Sem espaço e sem acento.</small>
                <?= erro($erros, 'usuario') ?>

                <label for="senha"><?= $novo ? 'Senha' : 'Nova senha' ?></label>
                <input id="senha" name="senha" type="text" value="" autocomplete="new-password" <?= $novo ? 'required' : '' ?> placeholder="<?= $novo ? 'Pelo menos 6 caracteres' : 'Deixe vazio para manter a senha atual' ?>">
                <?= erro($erros, 'senha') ?>

                <label for="validade">Pode usar até (opcional)</label>
                <input id="validade" name="validade" type="date" value="<?= h($form['validade']) ?>">
                <div class="linha">
                    <button type="button" class="botao sec peq" data-dias="7">7 dias de teste</button>
                    <button type="button" class="botao sec peq" data-dias="30">30 dias</button>
                    <button type="button" class="botao sec peq" data-dias="0">Sem validade</button>
                </div>
                <small class="dica">Depois dessa data o usuário não entra mais, mas os dados ficam guardados.</small>
                <?= erro($erros, 'validade') ?>

                <p class="linha" style="margin-top:20px">
                    <button class="botao" type="submit"><?= $novo ? 'Criar usuário e banco' : 'Salvar' ?></button>
                    <a class="botao sec" href="index.php">Cancelar</a>
                </p>
            </form>
        </div>
        <script>
            document.querySelectorAll('[data-dias]').forEach(function (b) {
                b.addEventListener('click', function () {
                    var d = parseInt(b.getAttribute('data-dias'), 10), campo = document.getElementById('validade');
                    if (!d) { campo.value = ''; return; }
                    var hoje = new Date(); hoje.setDate(hoje.getDate() + d);
                    campo.value = hoje.getFullYear() + '-' + String(hoje.getMonth() + 1).padStart(2, '0') + '-' + String(hoje.getDate()).padStart(2, '0');
                });
            });
            var banco = document.getElementById('banco'), nome = document.getElementById('nome'), previa = document.getElementById('previa');
            function atualizar() {
                var t = (banco.value.trim() || nome.value).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
                    .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^balcon_/, '');
                previa.textContent = t ? ('balcon_' + t).slice(0, 64) : 'balcon_...';
            }
            if (banco && previa) { banco.addEventListener('input', atualizar); nome.addEventListener('input', atualizar); }
        </script>

    <?php elseif ($tela === 'excluir'): $bloq = (int) $excluir['BLOQUEADO'] === 1; ?>
        <div class="cartao alerta-perigo">
            <h1>Excluir "<?= h($excluir['NOME']) ?>"?</h1>
            <p><strong>Atenção: isto não tem volta.</strong> Vai apagar para sempre o usuário <strong><?= h($excluir['USUARIO']) ?></strong>
               e o banco <strong><?= h($excluir['BANCO']) ?></strong>, com todos os clientes, produtos, vendas e crediário dele.</p>
            <?php if (!$bloq): ?>
            <p class="suave">Se você só quer tirar o acesso, use <strong>Bloquear</strong>: o usuário não entra mais e os dados ficam guardados.</p>
            <form method="post" action="index.php?acao=bloquear" style="margin-bottom:8px">
                <input type="hidden" name="token" value="<?= h(token()) ?>">
                <input type="hidden" name="id" value="<?= (int) $excluir['ID'] ?>">
                <input type="hidden" name="bloquear" value="1">
                <button class="botao sec" type="submit">Só bloquear (guardar os dados)</button>
            </form>
            <?php endif; ?>
            <form method="post" action="index.php?acao=excluir" id="form-excluir">
                <input type="hidden" name="token" value="<?= h(token()) ?>">
                <input type="hidden" name="id" value="<?= (int) $excluir['ID'] ?>">
                <label for="confirmar">Para confirmar, digite o usuário: <strong><?= h($excluir['USUARIO']) ?></strong></label>
                <input id="confirmar" name="confirmar" autocomplete="off" required>
                <?= erro($erros, 'confirmar') ?>
                <p class="linha" style="margin-top:20px">
                    <button class="botao perigo" type="submit">Excluir para sempre</button>
                    <a class="botao sec" href="index.php">Cancelar</a>
                </p>
            </form>
        </div>
        <script>
            document.getElementById('form-excluir').addEventListener('submit', function (ev) {
                if (!window.confirm('Tem certeza? O usuário e TODOS os dados dele serão apagados para sempre.')) { ev.preventDefault(); }
            });
        </script>

    <?php elseif ($tela === 'minha_senha'): $donoAtual = $pdo->query('SELECT USUARIO FROM DONO WHERE ID = 1')->fetchColumn(); ?>
        <div class="cartao">
            <h1>Meu login do painel</h1>
            <form method="post" action="index.php?acao=minha_senha">
                <input type="hidden" name="token" value="<?= h(token()) ?>">
                <label for="usuario">Usuário</label>
                <input id="usuario" name="usuario" value="<?= h($_POST['usuario'] ?? $donoAtual) ?>" required>
                <?= erro($erros, 'usuario') ?>
                <label for="nova">Senha nova</label>
                <input id="nova" name="nova" type="password" autocomplete="new-password" placeholder="Deixe vazio para manter">
                <?= erro($erros, 'nova') ?>
                <label for="atual">Senha atual (para confirmar)</label>
                <input id="atual" name="atual" type="password" autocomplete="current-password" required>
                <?= erro($erros, 'atual') ?>
                <p class="linha" style="margin-top:20px"><button class="botao" type="submit">Salvar</button> <a class="botao sec" href="index.php">Cancelar</a></p>
            </form>
        </div>
    <?php endif; ?>
</main>
<?php endif; ?>
<script>
    (function () {
        var raiz = document.documentElement;
        function atualizar() {
            var escuro = raiz.getAttribute('data-tema') === 'escuro';
            document.querySelectorAll('[data-tema-texto]').forEach(function (t) { t.textContent = escuro ? 'Tema claro' : 'Tema escuro'; });
        }
        document.querySelectorAll('[data-trocar-tema]').forEach(function (b) {
            b.addEventListener('click', function () {
                var escuro = raiz.getAttribute('data-tema') !== 'escuro';
                if (escuro) { raiz.setAttribute('data-tema', 'escuro'); } else { raiz.removeAttribute('data-tema'); }
                try { localStorage.setItem('balcon-tema', escuro ? 'escuro' : 'claro'); } catch (e) { }
                atualizar();
            });
        });
        atualizar();
    })();
</script>
</body>
</html>
