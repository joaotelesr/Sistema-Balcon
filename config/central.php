<?php
/**
 * central.php - Banco do painel do dono (balcon_painel).
 *
 * Guarda a lista de usuários do Balcon: login, senha (só o hash), o banco de cada um,
 * a validade (teste) e se está bloqueado. Também guarda o login do dono do sistema.
 * Na primeira vez que alguém abre o sistema, este banco é criado sozinho (não precisa importar nada).
 *
 * Usa o mesmo servidor, usuário e senha do MySQL que estão em config/conexao.php.
 */

const BANCO_PAINEL     = DB_PAINEL;      // nome definido em config/conexao.php
const PREFIXO_BANCO    = 'balcon_';       // todo banco de usuário começa assim (ex.: balcon_loja_da_maria)
const DONO_LOGIN_PADRAO = 'dono';
const DONO_SENHA_PADRAO = 'dono123';

/** Conexão com o servidor MySQL sem escolher banco (usada para criar bancos novos). */
function conectarServidor(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORTA . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USUARIO, DB_SENHA, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}

/** Conexão com o banco do painel. Cria o banco e as tabelas na primeira vez. */
function conectarPainel(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $srv = conectarServidor();
    $srv->exec('CREATE DATABASE IF NOT EXISTS `' . BANCO_PAINEL . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORTA . ';dbname=' . BANCO_PAINEL . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USUARIO, DB_SENHA, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec("CREATE TABLE IF NOT EXISTS USUARIOS_SISTEMA (
        ID          INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        NOME        VARCHAR(120) NOT NULL,
        USUARIO     VARCHAR(60)  NOT NULL,
        SENHA_HASH  VARCHAR(255) NOT NULL,
        BANCO       VARCHAR(64)  NOT NULL,
        VALIDADE    DATE         NULL,
        BLOQUEADO   TINYINT(1)   NOT NULL DEFAULT 0,
        CRIADO_EM   DATETIME     NOT NULL,
        ULTIMO_ACESSO DATETIME   NULL,
        UNIQUE KEY UQ_USUARIO (USUARIO),
        UNIQUE KEY UQ_BANCO (BANCO)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS DONO (
        ID         INT NOT NULL PRIMARY KEY,
        USUARIO    VARCHAR(60)  NOT NULL,
        SENHA_HASH VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if ((int) $pdo->query('SELECT COUNT(*) FROM DONO')->fetchColumn() === 0) {
        $st = $pdo->prepare('INSERT INTO DONO (ID, USUARIO, SENHA_HASH) VALUES (1, :u, :s)');
        $st->execute([':u' => DONO_LOGIN_PADRAO, ':s' => password_hash(DONO_SENHA_PADRAO, PASSWORD_DEFAULT)]);
    }

    return $pdo;
}

/** Transforma o nome digitado pelo dono no nome do banco (ex.: "Loja da Maria" -> balcon_loja_da_maria). */
function nomeDoBanco(string $texto): string
{
    $t = mb_strtolower(trim($texto), 'UTF-8');
    $t = strtr($t, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
                    'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o',
                    'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
    $t = preg_replace('/[^a-z0-9]+/', '_', $t);
    $t = trim((string) $t, '_');
    if (str_starts_with($t, PREFIXO_BANCO)) {
        $t = substr($t, strlen(PREFIXO_BANCO));
    }
    return $t === '' ? '' : substr(PREFIXO_BANCO . $t, 0, 64);
}

/** true se o banco existe no MySQL. */
function bancoExiste(string $banco): bool
{
    $st = conectarServidor()->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :b');
    $st->execute([':b' => $banco]);
    return (int) $st->fetchColumn() > 0;
}

/** true se o banco já tem as tabelas do Balcon (por exemplo, um banco que já estava em uso). */
function bancoTemBalcon(string $banco): bool
{
    $st = conectarServidor()->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :b AND UPPER(TABLE_NAME) = 'VENDAS'");
    $st->execute([':b' => $banco]);
    return (int) $st->fetchColumn() > 0;
}

/**
 * Cria um banco novo e vazio para um usuário, com as tabelas de database/balcon.sql.
 * Se o banco já existir e já tiver as tabelas do Balcon, só reaproveita (não apaga nada).
 */
function criarBancoDoUsuario(string $banco): void
{
    if (!preg_match('/^[a-z0-9_]{1,64}$/', $banco) || $banco === BANCO_PAINEL) {
        throw new InvalidArgumentException('Nome de banco inválido.');
    }

    if (bancoExiste($banco)) {
        if (bancoTemBalcon($banco)) {
            return;
        }
        $st = conectarServidor()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :b');
        $st->execute([':b' => $banco]);
        if ((int) $st->fetchColumn() > 0) {
            throw new InvalidArgumentException('Já existe um banco "' . $banco . '" com outras tabelas. Escolha outro nome.');
        }
    }

    $sql = (string) file_get_contents(RAIZ_PROJETO . '/database/balcon.sql');
    // Tira os comentários e os comandos que criam/escolhem o banco "balcon" (aqui o banco é o do usuário)
    $linhas = [];
    foreach (preg_split('/\R/', $sql) as $linha) {
        $l = trim($linha);
        if ($l === '' || str_starts_with($l, '--')) {
            continue;
        }
        if (preg_match('/^(DROP DATABASE|CREATE DATABASE|USE)\b/i', $l)) {
            continue;
        }
        $linhas[] = $linha;
    }
    $comandos = array_filter(array_map('trim', preg_split('/;\s*\R/', implode("\n", $linhas) . "\n")));

    $srv = conectarServidor();
    $srv->exec('CREATE DATABASE IF NOT EXISTS `' . $banco . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORTA . ';dbname=' . $banco . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USUARIO, DB_SENHA, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach ($comandos as $cmd) {
        $cmd = rtrim($cmd, "; \n\r\t");
        if ($cmd !== '') {
            $pdo->exec($cmd);
        }
    }
}

/** Busca um usuário do Balcon pelo login (ou null). */
function buscarUsuarioSistema(string $usuario): ?array
{
    $st = conectarPainel()->prepare('SELECT * FROM USUARIOS_SISTEMA WHERE USUARIO = :u');
    $st->execute([':u' => mb_strtolower(trim($usuario), 'UTF-8')]);
    $l = $st->fetch();
    return $l ?: null;
}

/** Busca um usuário do Balcon pelo número (ou null). */
function buscarUsuarioSistemaPorId(int $id): ?array
{
    $st = conectarPainel()->prepare('SELECT * FROM USUARIOS_SISTEMA WHERE ID = :id');
    $st->execute([':id' => $id]);
    $l = $st->fetch();
    return $l ?: null;
}

/** '' se o usuário pode entrar; senão a mensagem do motivo (bloqueado ou teste vencido). */
function motivoSemAcesso(array $u): string
{
    if ((int) $u['BLOQUEADO'] === 1) {
        return 'Seu acesso está bloqueado. Fale com o responsável pelo sistema.';
    }
    if (!empty($u['VALIDADE']) && $u['VALIDADE'] < date('Y-m-d')) {
        return 'Seu período de uso terminou em ' . date('d/m/Y', strtotime($u['VALIDADE'])) . '. Fale com o responsável pelo sistema.';
    }
    return '';
}

/** Apaga o banco do usuário e o cadastro dele no painel. Não tem volta. */
function excluirUsuarioEBanco(array $u): void
{
    $banco = (string) $u['BANCO'];
    if (!preg_match('/^[a-z0-9_]{1,64}$/', $banco) || $banco === BANCO_PAINEL || !str_starts_with($banco, PREFIXO_BANCO)) {
        throw new InvalidArgumentException('Nome de banco inválido.');
    }
    conectarServidor()->exec('DROP DATABASE IF EXISTS `' . $banco . '`');
    conectarPainel()->prepare('DELETE FROM USUARIOS_SISTEMA WHERE ID = :id')->execute([':id' => (int) $u['ID']]);
}
