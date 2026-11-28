<?php
/**
 * autenticacao.php - Login do sistema.
 *
 * É carregado pelo config.php. Toda página do admin que inclui o config.php já fica protegida:
 * sem login, a pessoa é levada para admin/login.php (e os endereços que devolvem JSON
 * respondem "401 - faça login"). Só login.php fica aberto, porque define PAGINA_PUBLICA.
 *
 * Os usuários são cadastrados no painel do dono (endereço /balcon/dono/). Cada usuário tem
 * o próprio banco de dados: ao entrar, o sistema passa a usar o banco dele.
 * Se o dono bloquear o usuário ou a validade vencer, ele sai do sistema no próximo clique.
 */

require_once __DIR__ . '/central.php';

// Depois de quanto tempo parado o sistema pede o login de novo (em segundos): 8 horas
const LOGIN_TEMPO_INATIVO = 8 * 60 * 60;

// Depois de 5 senhas erradas seguidas, espera 60 segundos para tentar de novo
const LOGIN_MAX_TENTATIVAS  = 5;
const LOGIN_ESPERA_SEGUNDOS = 60;

/** true quando há alguém logado nesta sessão (e não passou o tempo de inatividade). */
function usuarioLogado(): bool
{
    if (empty($_SESSION['login_usuario'])) {
        return false;
    }
    $ultimo = (int) ($_SESSION['login_ultimo_acesso'] ?? 0);
    if ($ultimo > 0 && time() - $ultimo > LOGIN_TEMPO_INATIVO) {
        unset($_SESSION['login_usuario'], $_SESSION['login_ultimo_acesso'], $_SESSION['login_token'], $_SESSION['login_id'], $_SESSION['login_banco']);
        $_SESSION['login_expirou'] = true;
        return false;
    }
    // Confere no painel do dono se o usuário ainda existe, não está bloqueado e não venceu
    try {
        $u = buscarUsuarioSistemaPorId((int) ($_SESSION['login_id'] ?? 0));
    } catch (Throwable $ex) {
        $u = null;
    }
    $motivo = $u === null ? 'Seu usuário não existe mais. Fale com o responsável pelo sistema.' : motivoSemAcesso($u);
    if ($motivo !== '' || $u['BANCO'] !== ($_SESSION['login_banco'] ?? '')) {
        unset($_SESSION['login_usuario'], $_SESSION['login_ultimo_acesso'], $_SESSION['login_token'], $_SESSION['login_id'], $_SESSION['login_banco']);
        $_SESSION['login_motivo'] = $motivo !== '' ? $motivo : 'Entre de novo para continuar.';
        return false;
    }
    $_SESSION['login_usuario']       = $u['USUARIO'];
    $_SESSION['login_ultimo_acesso'] = time();
    return true;
}

/** Bloqueia a página atual se ninguém estiver logado. */
function exigirLogin(): void
{
    if (usuarioLogado()) {
        return;
    }

    $pagina = basename($_SERVER['SCRIPT_NAME'] ?? '');

    // Pedidos feitos pelo JavaScript (fetch) ou endereços que devolvem JSON: responde 401 em JSON
    $modo   = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '';
    $ehAjax = ($modo !== '' && $modo !== 'navigate')
        || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
        || in_array($pagina, ['buscar.php', 'produto_cadastro_rapido.php'], true);

    if ($ehAjax) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'erro' => 'Sua sessão terminou. Recarregue a página e faça login de novo.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Guarda a página pedida para voltar a ela depois do login (só páginas do próprio admin)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $_SESSION['login_voltar'] = $pagina . (empty($_GET) ? '' : '?' . http_build_query($_GET));
    }

    header('Location: login.php');
    exit;
}

/**
 * Confere usuário e senha. Devolve '' quando deu certo, ou a mensagem de erro.
 */
function tentarLogin(string $usuario, string $senha): string
{
    $bloqueadoAte = (int) ($_SESSION['login_bloqueado_ate'] ?? 0);
    if ($bloqueadoAte > time()) {
        return 'Muitas tentativas erradas. Aguarde ' . ($bloqueadoAte - time()) . ' segundos e tente de novo.';
    }

    $u       = buscarUsuarioSistema($usuario);
    $senhaOk = password_verify($senha, $u['SENHA_HASH'] ?? '$2y$10$abcdefghijklmnopqrstuuDoE8Kq2r0Gk6G6p2S9n8pY1U7xW9Ri');

    if ($u === null || !$senhaOk) {
        $erros = (int) ($_SESSION['login_erros'] ?? 0) + 1;
        $_SESSION['login_erros'] = $erros;
        if ($erros >= LOGIN_MAX_TENTATIVAS) {
            $_SESSION['login_erros'] = 0;
            $_SESSION['login_bloqueado_ate'] = time() + LOGIN_ESPERA_SEGUNDOS;
            return 'Muitas tentativas erradas. Aguarde ' . LOGIN_ESPERA_SEGUNDOS . ' segundos e tente de novo.';
        }
        return 'Usuário ou senha incorretos.';
    }

    $motivo = motivoSemAcesso($u);
    if ($motivo !== '') {
        return $motivo;
    }
    if (!bancoTemBalcon($u['BANCO'])) {
        return 'O banco deste usuário não foi encontrado. Fale com o responsável pelo sistema.';
    }

    // Login certo: troca o id da sessão (evita que alguém reaproveite uma sessão antiga)
    session_regenerate_id(true);
    unset($_SESSION['login_erros'], $_SESSION['login_bloqueado_ate']);
    $_SESSION['login_usuario']       = $u['USUARIO'];
    $_SESSION['login_id']            = (int) $u['ID'];
    $_SESSION['login_banco']         = $u['BANCO'];
    conectarPainel()->prepare('UPDATE USUARIOS_SISTEMA SET ULTIMO_ACESSO = NOW() WHERE ID = :id')->execute([':id' => (int) $u['ID']]);
    $_SESSION['login_ultimo_acesso'] = time();
    $_SESSION['login_token']         = bin2hex(random_bytes(16));
    return '';
}

/** Para onde ir depois do login: a página que a pessoa tinha pedido, ou o Painel. */
function paginaDepoisDoLogin(): string
{
    $voltar = (string) ($_SESSION['login_voltar'] ?? '');
    unset($_SESSION['login_voltar']);
    // Aceita só um arquivo .php desta pasta (nada de endereços de outros sites)
    if (preg_match('/^[a-z0-9_]+\.php(\?[^\r\n]*)?$/i', $voltar) && !str_starts_with($voltar, 'login.php') && !str_starts_with($voltar, 'logout.php')) {
        return $voltar;
    }
    return 'index.php';
}

/** Código que vai escondido no botão Sair (impede que outro site faça a loja sair sozinha). */
function tokenLogin(): string
{
    if (empty($_SESSION['login_token'])) {
        $_SESSION['login_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['login_token'];
}

/** Sai do sistema: apaga os dados da sessão (as preferências do navegador, como o tema, ficam). */
function encerrarLogin(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}
