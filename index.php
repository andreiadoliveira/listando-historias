<?php
/**
 * ============================================================================
 * LISTANDO HISTÓRIAS — BiblioDeka & FilmoDeka (Edição Web PHP + MySQL)
 * ============================================================================
 * Arquitetura em arquivo único (index.php):
 * 1. Criação automática das tabelas MySQL (`bibliodeka` e `filmodeka`) na
 *    primeira execução.
 * 2. Área Pública: Qualquer visitante pode navegar pelo catálogo, filtrar,
 *    alternar entre cards/tabela, consultar o Dashboard & Estatísticas e
 *    exportar dados públicos.
 * 3. Área Administrativa Protegida por Senha (Sessão PHP):
 *    Cadastrar, editar, excluir, atualizar páginas/episódios rapidamente e
 *    importar planilhas CSV ou backups JSON.
 * ============================================================================
 */

declare(strict_types=1);
session_start();

// ============================================================================
// 1. CARREGAMENTO SEGURO DE CONFIGURAÇÃO EXTERNA (FORA DA PASTA PÚBLICA)
//    Procura em 2 níveis acima (raiz da conta), 1 nível acima (public_html)
//    ou na mesma pasta do index.php.
// ============================================================================
$externalConfigCandidates = [
    dirname(__DIR__, 2) . '/deka_config.php', // Raiz da conta (/home/usuario/deka_config.php)
    dirname(__DIR__) . '/deka_config.php',    // Um nível acima (public_html/deka_config.php)
    __DIR__ . '/deka_config.php',             // Mesma pasta do index.php
];

foreach ($externalConfigCandidates as $cfgPath) {
    if (is_file($cfgPath) && is_readable($cfgPath)) {
        require_once $cfgPath;
        break;
    }
}

if (!defined('DB_HOST'))    define('DB_HOST', 'localhost');
if (!defined('DB_NAME'))    define('DB_NAME', 'deka_cultural');
if (!defined('DB_USER'))    define('DB_USER', 'seu_usuario_mysql');
if (!defined('DB_PASS'))    define('DB_PASS', 'sua_senha_mysql');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// Hash bcrypt da senha administrativa (gere o seu via `password_hash('sua_senha', PASSWORD_DEFAULT)`)
// O hash padrão abaixo corresponde a: deka2026
if (!defined('ADMIN_PASSWORD_HASH')) {
    define('ADMIN_PASSWORD_HASH', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');
}

// ============================================================================
// 2. CONEXÃO PDO E AUTO-INSTALAÇÃO DAS TABELAS RELACIONAIS
// ============================================================================
function getPdo(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    ensureSchema($pdo);
    return $pdo;
}

function ensureSchema(PDO $pdo): void {
    // Tabela relacional BiblioDeka
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bibliodeka (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            titulo VARCHAR(255) NOT NULL,
            status VARCHAR(60) NOT NULL DEFAULT 'Quero Ler',
            data_inicio DATE NULL,
            data_termino DATE NULL,
            genero_textual VARCHAR(120) NULL,
            genero_tematico VARCHAR(120) NULL,
            autor VARCHAR(255) NULL,
            nacionalidade VARCHAR(120) NULL,
            nota DECIMAL(3,1) NOT NULL DEFAULT 0.0,
            formato VARCHAR(60) NULL DEFAULT 'paperback',
            total_paginas INT UNSIGNED NOT NULL DEFAULT 0,
            paginas_lidas INT UNSIGNED NOT NULL DEFAULT 0,
            desafio VARCHAR(255) NULL,
            link VARCHAR(500) NULL,
            acervo_pessoal TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_biblio_status (status),
            INDEX idx_biblio_desafio (desafio),
            INDEX idx_biblio_termino (data_termino)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // Tabela relacional FilmoDeka
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS filmodeka (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            titulo VARCHAR(255) NOT NULL,
            tipo VARCHAR(100) NOT NULL DEFAULT 'Longa Metragem',
            ano SMALLINT UNSIGNED NULL,
            status VARCHAR(60) NOT NULL DEFAULT 'Quero Ver',
            assistido_em DATE NULL,
            genero VARCHAR(120) NULL,
            nota DECIMAL(3,1) NOT NULL DEFAULT 0.0,
            direcao VARCHAR(255) NULL,
            roteiro VARCHAR(255) NULL,
            formato VARCHAR(80) NULL DEFAULT 'Streaming',
            canal VARCHAR(120) NULL,
            desafio VARCHAR(255) NULL,
            total_episodios INT UNSIGNED NOT NULL DEFAULT 0,
            episodios_vistos INT UNSIGNED NOT NULL DEFAULT 0,
            temporada VARCHAR(100) NULL,
            link VARCHAR(500) NULL,
            acervo_pessoal TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_filmo_status (status),
            INDEX idx_filmo_desafio (desafio),
            INDEX idx_filmo_assistido (assistido_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
}

function isAdmin(): bool {
    return !empty($_SESSION['deka_admin_auth']) && $_SESSION['deka_admin_auth'] === true;
}

function getCsrfToken(): string {
    if (empty($_SESSION['deka_csrf'])) {
        $_SESSION['deka_csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['deka_csrf'];
}

function normalizeDateOrNull(?string $val): ?string {
    $v = trim((string)$val);
    if ($v === '') return null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;
    if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $v, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    return null;
}

function formatBiblioRow(array $r): array {
    return [
        'id'              => (string)$r['id'],
        'titulo'          => (string)$r['titulo'],
        'status'          => (string)$r['status'],
        'data_inicio'     => $r['data_inicio'] ?? '',
        'data_termino'    => $r['data_termino'] ?? '',
        'genero_textual'  => $r['genero_textual'] ?? '',
        'genero_tematico' => $r['genero_tematico'] ?? '',
        'autor'           => $r['autor'] ?? '',
        'nacionalidade'   => $r['nacionalidade'] ?? '',
        'nota'            => (float)$r['nota'],
        'formato'         => $r['formato'] ?? 'paperback',
        'total_paginas'   => (int)$r['total_paginas'],
        'paginas_lidas'   => (int)$r['paginas_lidas'],
        'desafio'         => $r['desafio'] ?? '',
        'link'            => $r['link'] ?? '',
        'acervo_pessoal'  => (bool)$r['acervo_pessoal'],
    ];
}

function formatFilmoRow(array $r): array {
    return [
        'id'               => (string)$r['id'],
        'titulo'           => (string)$r['titulo'],
        'tipo'             => (string)$r['tipo'],
        'ano'              => $r['ano'] !== null ? (int)$r['ano'] : '',
        'status'           => (string)$r['status'],
        'assistido_em'     => $r['assistido_em'] ?? '',
        'genero'           => $r['genero'] ?? '',
        'nota'             => (float)$r['nota'],
        'direcao'          => $r['direcao'] ?? '',
        'roteiro'          => $r['roteiro'] ?? '',
        'formato'          => $r['formato'] ?? 'Streaming',
        'canal'            => $r['canal'] ?? '',
        'desafio'          => $r['desafio'] ?? '',
        'total_episodios'  => (int)$r['total_episodios'],
        'episodios_vistos' => (int)$r['episodios_vistos'],
        'temporada'        => $r['temporada'] ?? '',
        'link'             => $r['link'] ?? '',
        'acervo_pessoal'   => (bool)$r['acervo_pessoal'],
    ];
}

// ============================================================================
// 3. ENDPOINT API JSON (AJAX)
// ============================================================================
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = (string)$_GET['api'];
    $rawBody = file_get_contents('php://input');
    $body = json_decode($rawBody ?: '{}', true) ?: [];

    try {
        $pdo = getPdo();

        // Listar registros públicos
        if ($action === 'list') {
            $books = array_map('formatBiblioRow', $pdo->query("SELECT * FROM bibliodeka ORDER BY id DESC")->fetchAll());
            $movies = array_map('formatFilmoRow', $pdo->query("SELECT * FROM filmodeka ORDER BY id DESC")->fetchAll());
            echo json_encode([
                'ok'         => true,
                'isAdmin'    => isAdmin(),
                'csrf'       => getCsrfToken(),
                'bibliodeka' => $books,
                'filmodeka'  => $movies,
            ]);
            exit;
        }

        // Login administrativo com proteção contra força bruta e password_verify
        if ($action === 'login') {
            $attempts = (int)($_SESSION['deka_login_attempts'] ?? 0);
            $lockUntil = (int)($_SESSION['deka_login_lock_until'] ?? 0);

            if ($lockUntil > time()) {
                $wait = $lockUntil - time();
                http_response_code(429);
                echo json_encode(['ok' => false, 'error' => "Muitas tentativas. Aguarde {$wait}s para tentar novamente."]);
                exit;
            }

            $pass = (string)($body['password'] ?? '');
            $valid = false;

            if (defined('ADMIN_PASSWORD') && ADMIN_PASSWORD !== '') {
                $valid = hash_equals((string)ADMIN_PASSWORD, $pass);
            } else {
                $valid = password_verify($pass, ADMIN_PASSWORD_HASH);
            }

            if ($valid) {
                session_regenerate_id(true);
                $_SESSION['deka_admin_auth'] = true;
                $_SESSION['deka_login_attempts'] = 0;
                unset($_SESSION['deka_login_lock_until']);
                echo json_encode([
                    'ok'      => true,
                    'isAdmin' => true,
                    'csrf'    => getCsrfToken(),
                ]);
            } else {
                $attempts++;
                $_SESSION['deka_login_attempts'] = $attempts;
                if ($attempts >= 5) {
                    $_SESSION['deka_login_lock_until'] = time() + 60; // Bloqueia por 60 segundos
                    $_SESSION['deka_login_attempts'] = 0;
                }
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Senha incorreta.']);
            }
            exit;
        }

        // Logout administrativo
        if ($action === 'logout') {
            $_SESSION['deka_admin_auth'] = false;
            unset($_SESSION['deka_admin_auth']);
            echo json_encode(['ok' => true, 'isAdmin' => false]);
            exit;
        }

        // Todas as ações abaixo exigem autenticação de administrador + CSRF
        if (!isAdmin()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Acesso restrito. Faça login como administrador.']);
            exit;
        }

        $clientCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf'] ?? '');
        if (!hash_equals(getCsrfToken(), (string)$clientCsrf)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Token de segurança inválido. Recarregue a página.']);
            exit;
        }

        // Salvar (Insert ou Update) BiblioDeka
        if ($action === 'save_biblio') {
            $id = !empty($body['id']) && ctype_digit((string)$body['id']) ? (int)$body['id'] : null;
            $titulo = trim((string)($body['titulo'] ?? ''));
            if ($titulo === '') {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'O título é obrigatório.']);
                exit;
            }

            $params = [
                ':titulo'          => $titulo,
                ':status'          => trim((string)($body['status'] ?? 'Quero Ler')),
                ':data_inicio'     => normalizeDateOrNull($body['data_inicio'] ?? null),
                ':data_termino'    => normalizeDateOrNull($body['data_termino'] ?? null),
                ':genero_textual'  => trim((string)($body['genero_textual'] ?? '')),
                ':genero_tematico' => trim((string)($body['genero_tematico'] ?? '')),
                ':autor'           => trim((string)($body['autor'] ?? '')),
                ':nacionalidade'   => trim((string)($body['nacionalidade'] ?? '')),
                ':nota'            => max(0, min(5, (float)($body['nota'] ?? 0))),
                ':formato'         => trim((string)($body['formato'] ?? 'paperback')),
                ':total_paginas'   => max(0, (int)($body['total_paginas'] ?? 0)),
                ':paginas_lidas'   => max(0, (int)($body['paginas_lidas'] ?? 0)),
                ':desafio'         => trim((string)($body['desafio'] ?? '')),
                ':link'            => trim((string)($body['link'] ?? '')),
                ':acervo_pessoal'  => !empty($body['acervo_pessoal']) ? 1 : 0,
            ];

            if ($id) {
                $params[':id'] = $id;
                $sql = "UPDATE bibliodeka SET
                    titulo = :titulo, status = :status, data_inicio = :data_inicio, data_termino = :data_termino,
                    genero_textual = :genero_textual, genero_tematico = :genero_tematico, autor = :autor,
                    nacionalidade = :nacionalidade, nota = :nota, formato = :formato,
                    total_paginas = :total_paginas, paginas_lidas = :paginas_lidas,
                    desafio = :desafio, link = :link, acervo_pessoal = :acervo_pessoal
                    WHERE id = :id";
                $pdo->prepare($sql)->execute($params);
            } else {
                $sql = "INSERT INTO bibliodeka
                    (titulo, status, data_inicio, data_termino, genero_textual, genero_tematico, autor, nacionalidade, nota, formato, total_paginas, paginas_lidas, desafio, link, acervo_pessoal)
                    VALUES
                    (:titulo, :status, :data_inicio, :data_termino, :genero_textual, :genero_tematico, :autor, :nacionalidade, :nota, :formato, :total_paginas, :paginas_lidas, :desafio, :link, :acervo_pessoal)";
                $pdo->prepare($sql)->execute($params);
                $id = (int)$pdo->lastInsertId();
            }

            $row = $pdo->prepare("SELECT * FROM bibliodeka WHERE id = ?");
            $row->execute([$id]);
            echo json_encode(['ok' => true, 'item' => formatBiblioRow($row->fetch())]);
            exit;
        }

        // Salvar (Insert ou Update) FilmoDeka
        if ($action === 'save_filmo') {
            $id = !empty($body['id']) && ctype_digit((string)$body['id']) ? (int)$body['id'] : null;
            $titulo = trim((string)($body['titulo'] ?? ''));
            if ($titulo === '') {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'O título é obrigatório.']);
                exit;
            }

            $anoRaw = trim((string)($body['ano'] ?? ''));
            $ano = ($anoRaw !== '' && is_numeric($anoRaw)) ? (int)$anoRaw : null;

            $params = [
                ':titulo'           => $titulo,
                ':tipo'             => trim((string)($body['tipo'] ?? 'Longa Metragem')),
                ':ano'              => $ano,
                ':status'           => trim((string)($body['status'] ?? 'Quero Ver')),
                ':assistido_em'     => normalizeDateOrNull($body['assistido_em'] ?? null),
                ':genero'           => trim((string)($body['genero'] ?? '')),
                ':nota'             => max(0, min(5, (float)($body['nota'] ?? 0))),
                ':direcao'          => trim((string)($body['direcao'] ?? '')),
                ':roteiro'          => trim((string)($body['roteiro'] ?? '')),
                ':formato'          => trim((string)($body['formato'] ?? 'Streaming')),
                ':canal'            => trim((string)($body['canal'] ?? '')),
                ':desafio'          => trim((string)($body['desafio'] ?? '')),
                ':total_episodios'  => max(0, (int)($body['total_episodios'] ?? 0)),
                ':episodios_vistos' => max(0, (int)($body['episodios_vistos'] ?? 0)),
                ':temporada'        => trim((string)($body['temporada'] ?? '')),
                ':link'             => trim((string)($body['link'] ?? '')),
                ':acervo_pessoal'   => !empty($body['acervo_pessoal']) ? 1 : 0,
            ];

            if ($id) {
                $params[':id'] = $id;
                $sql = "UPDATE filmodeka SET
                    titulo = :titulo, tipo = :tipo, ano = :ano, status = :status, assistido_em = :assistido_em,
                    genero = :genero, nota = :nota, direcao = :direcao, roteiro = :roteiro,
                    formato = :formato, canal = :canal, desafio = :desafio,
                    total_episodios = :total_episodios, episodios_vistos = :episodios_vistos,
                    temporada = :temporada, link = :link, acervo_pessoal = :acervo_pessoal
                    WHERE id = :id";
                $pdo->prepare($sql)->execute($params);
            } else {
                $sql = "INSERT INTO filmodeka
                    (titulo, tipo, ano, status, assistido_em, genero, nota, direcao, roteiro, formato, canal, desafio, total_episodios, episodios_vistos, temporada, link, acervo_pessoal)
                    VALUES
                    (:titulo, :tipo, :ano, :status, :assistido_em, :genero, :nota, :direcao, :roteiro, :formato, :canal, :desafio, :total_episodios, :episodios_vistos, :temporada, :link, :acervo_pessoal)";
                $pdo->prepare($sql)->execute($params);
                $id = (int)$pdo->lastInsertId();
            }

            $row = $pdo->prepare("SELECT * FROM filmodeka WHERE id = ?");
            $row->execute([$id]);
            echo json_encode(['ok' => true, 'item' => formatFilmoRow($row->fetch())]);
            exit;
        }

        // Excluir registro
        if ($action === 'delete') {
            $category = $body['category'] ?? '';
            $id = (int)($body['id'] ?? 0);
            if ($id <= 0 || !in_array($category, ['biblio', 'filmo'], true)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Parâmetros de exclusão inválidos.']);
                exit;
            }
            $table = $category === 'biblio' ? 'bibliodeka' : 'filmodeka';
            $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
            echo json_encode(['ok' => true]);
            exit;
        }

        // Importação em lote (CSV ou JSON)
        if ($action === 'import_batch') {
            $mode = ($body['mode'] ?? 'merge') === 'replace' ? 'replace' : 'merge';
            $target = $body['target'] ?? 'both'; // 'biblio', 'filmo' ou 'both'
            $books = is_array($body['bibliodeka'] ?? null) ? $body['bibliodeka'] : [];
            $movies = is_array($body['filmodeka'] ?? null) ? $body['filmodeka'] : [];

            $pdo->beginTransaction();
            try {
                if ($mode === 'replace') {
                    if ($target === 'biblio' || $target === 'both') {
                        $pdo->exec("DELETE FROM bibliodeka");
                    }
                    if ($target === 'filmo' || $target === 'both') {
                        $pdo->exec("DELETE FROM filmodeka");
                    }
                }

                $stmtB = $pdo->prepare("INSERT INTO bibliodeka
                    (titulo, status, data_inicio, data_termino, genero_textual, genero_tematico, autor, nacionalidade, nota, formato, total_paginas, paginas_lidas, desafio, link, acervo_pessoal)
                    VALUES
                    (:titulo, :status, :data_inicio, :data_termino, :genero_textual, :genero_tematico, :autor, :nacionalidade, :nota, :formato, :total_paginas, :paginas_lidas, :desafio, :link, :acervo_pessoal)");

                $countB = 0;
                foreach ($books as $b) {
                    $titulo = trim((string)($b['titulo'] ?? ''));
                    if ($titulo === '') continue;
                    $stmtB->execute([
                        ':titulo'          => $titulo,
                        ':status'          => trim((string)($b['status'] ?? 'Quero Ler')),
                        ':data_inicio'     => normalizeDateOrNull($b['data_inicio'] ?? null),
                        ':data_termino'    => normalizeDateOrNull($b['data_termino'] ?? null),
                        ':genero_textual'  => trim((string)($b['genero_textual'] ?? '')),
                        ':genero_tematico' => trim((string)($b['genero_tematico'] ?? '')),
                        ':autor'           => trim((string)($b['autor'] ?? '')),
                        ':nacionalidade'   => trim((string)($b['nacionalidade'] ?? '')),
                        ':nota'            => max(0, min(5, (float)($b['nota'] ?? 0))),
                        ':formato'         => trim((string)($b['formato'] ?? 'paperback')),
                        ':total_paginas'   => max(0, (int)($b['total_paginas'] ?? 0)),
                        ':paginas_lidas'   => max(0, (int)($b['paginas_lidas'] ?? 0)),
                        ':desafio'         => trim((string)($b['desafio'] ?? '')),
                        ':link'            => trim((string)($b['link'] ?? '')),
                        ':acervo_pessoal'  => !empty($b['acervo_pessoal']) ? 1 : 0,
                    ]);
                    $countB++;
                }

                $stmtF = $pdo->prepare("INSERT INTO filmodeka
                    (titulo, tipo, ano, status, assistido_em, genero, nota, direcao, roteiro, formato, canal, desafio, total_episodios, episodios_vistos, temporada, link, acervo_pessoal)
                    VALUES
                    (:titulo, :tipo, :ano, :status, :assistido_em, :genero, :nota, :direcao, :roteiro, :formato, :canal, :desafio, :total_episodios, :episodios_vistos, :temporada, :link, :acervo_pessoal)");

                $countF = 0;
                foreach ($movies as $f) {
                    $titulo = trim((string)($f['titulo'] ?? ''));
                    if ($titulo === '') continue;
                    $anoRaw = trim((string)($f['ano'] ?? ''));
                    $ano = ($anoRaw !== '' && is_numeric($anoRaw)) ? (int)$anoRaw : null;
                    $stmtF->execute([
                        ':titulo'           => $titulo,
                        ':tipo'             => trim((string)($f['tipo'] ?? 'Longa Metragem')),
                        ':ano'              => $ano,
                        ':status'           => trim((string)($f['status'] ?? 'Quero Ver')),
                        ':assistido_em'     => normalizeDateOrNull($f['assistido_em'] ?? null),
                        ':genero'           => trim((string)($f['genero'] ?? '')),
                        ':nota'             => max(0, min(5, (float)($f['nota'] ?? 0))),
                        ':direcao'          => trim((string)($f['direcao'] ?? '')),
                        ':roteiro'          => trim((string)($f['roteiro'] ?? '')),
                        ':formato'          => trim((string)($f['formato'] ?? 'Streaming')),
                        ':canal'            => trim((string)($f['canal'] ?? '')),
                        ':desafio'          => trim((string)($f['desafio'] ?? '')),
                        ':total_episodios'  => max(0, (int)($f['total_episodios'] ?? 0)),
                        ':episodios_vistos' => max(0, (int)($f['episodios_vistos'] ?? 0)),
                        ':temporada'        => trim((string)($f['temporada'] ?? '')),
                        ':link'             => trim((string)($f['link'] ?? '')),
                        ':acervo_pessoal'   => !empty($f['acervo_pessoal']) ? 1 : 0,
                    ]);
                    $countF++;
                }

                $pdo->commit();
                echo json_encode(['ok' => true, 'importedBooks' => $countB, 'importedMovies' => $countF]);
            } catch (Throwable $txErr) {
                $pdo->rollBack();
                throw $txErr;
            }
            exit;
        }

        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Ação desconhecida.']);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'ok'    => false,
            'error' => 'Erro no servidor/banco MySQL: ' . $e->getMessage()
        ]);
    }
    exit;
}

// ============================================================================
// 4. CARGA INICIAL DA PÁGINA HTML
// ============================================================================
$dbError = null;
$initialBooks = [];
$initialMovies = [];

try {
    $pdo = getPdo();
    $initialBooks = array_map('formatBiblioRow', $pdo->query("SELECT * FROM bibliodeka ORDER BY id DESC")->fetchAll());
    $initialMovies = array_map('formatFilmoRow', $pdo->query("SELECT * FROM filmodeka ORDER BY id DESC")->fetchAll());
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$initialIsAdmin = isAdmin();
$csrfToken = getCsrfToken();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Listando Histórias</title>
  <!-- Google Fonts: Playfair Display & Plus Jakarta Sans -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <!-- Font Awesome 6 -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" />
  <!-- Tailwind CSS -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          colors: {
            paper: '#F8F4EC',
            cardbg: '#FCF9F2',
            cream: '#F1ECE1',
            sand: '#E4DCCB',
            goldborder: '#DFD3BA',
            goldtext: '#9E7B2F',
            ink: '#2E2559',
            muted: '#6E687E',
            wine: '#5E549A',
            winedark: '#494082',
            lavender: '#A69ECE',
            terracotta: '#8E79B9',
            sage: '#3D7A63',
          },
          fontFamily: {
            serif: ['"Playfair Display"', 'Georgia', 'serif'],
            sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
          }
        }
      }
    };
  </script>
  <style>
    body {
      background-color: #F8F4EC;
      background-image: radial-gradient(#DFD6C5 1px, transparent 1px);
      background-size: 20px 20px;
      color: #2E2559;
      font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
    }
    .font-editorial { font-family: 'Playfair Display', Georgia, serif; }
    ::-webkit-scrollbar { width: 8px; height: 8px; }
    ::-webkit-scrollbar-track { background: #F1ECE1; }
    ::-webkit-scrollbar-thumb { background: #D5CBB7; border-radius: 9999px; }
    ::-webkit-scrollbar-thumb:hover { background: #5E549A; }
  </style>
</head>
<body class="min-h-screen flex flex-col antialiased selection:bg-wine selection:text-white">

  <!-- ===================================================================== -->
  <!-- CABEÇALHO EDITORIAL COM CONTROLE DE ACESSO ADMINISTRATIVO             -->
  <!-- ===================================================================== -->
  <header class="bg-cardbg/95 backdrop-blur-xs border-b border-sand sticky top-0 z-30 shadow-2xs">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
      <!-- Linha 1: Marca e Botões -->
      <div class="py-4 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 border-b border-sand/60">
        <div>
          <div class="flex items-center gap-3">
            <span class="w-9 h-9 rounded-full bg-wine text-white flex items-center justify-center font-editorial font-bold text-lg shadow-xs">
              <i class="fa-solid fa-sparkles text-sm"></i>
            </span>
            <h1 class="font-editorial text-2xl sm:text-3xl font-bold tracking-tight text-ink">
              LISTANDO <span class="text-wine font-semibold">HISTÓRIAS</span>
            </h1>
            <span id="adminBadgeHeader" class="<?= $initialIsAdmin ? '' : 'hidden' ?> px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
              <i class="fa-solid fa-unlock-keyhole mr-1"></i>Modo Admin
            </span>
          </div>
          <p class="text-xs sm:text-sm text-muted mt-0.5">Caderno de curadoria literária, audiovisual e acompanhamento de desafios</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <!-- Botões exclusivos do Administrador -->
          <div id="adminToolbar" class="<?= $initialIsAdmin ? 'flex' : 'hidden' ?> flex-wrap items-center gap-2">
            <button type="button" onclick="openEntryModal('biblio')" class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-wine hover:bg-winedark text-white text-xs sm:text-sm font-semibold transition shadow-2xs cursor-pointer">
              <i class="fa-solid fa-book-open"></i>
              <span>+ Livro</span>
            </button>
            <button type="button" onclick="openEntryModal('filmo')" class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-lavender hover:bg-wine text-white text-xs sm:text-sm font-semibold transition shadow-2xs cursor-pointer">
              <i class="fa-solid fa-film"></i>
              <span>+ Filme / Série</span>
            </button>
            <button type="button" onclick="openUnifiedImportModal('csv')" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-cardbg hover:bg-cream text-ink text-xs sm:text-sm font-medium border border-sand transition cursor-pointer">
              <i class="fa-solid fa-file-import text-wine"></i>
              <span>Importar</span>
            </button>
            <div class="h-6 w-px bg-sand mx-0.5 hidden sm:block"></div>
          </div>

          <!-- Exportação pública -->
          <a href="https://andreiadoliveira.com.br/" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-cardbg hover:bg-cream text-ink text-xs sm:text-sm font-medium border border-sand transition">
            <i class="fa-solid fa-house text-wine"></i>
            <span>Site Principal</span>
          </a>

          <button type="button" onclick="openExportModal()" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-cardbg hover:bg-cream text-ink text-xs sm:text-sm font-medium border border-sand transition cursor-pointer">
            <i class="fa-solid fa-file-export text-wine"></i>
            <span>Exportar</span>
          </button>

          <!-- Botão de Login / Sair da Área Administrativa -->
          <button type="button" id="btnOpenLogin" onclick="openLoginModal()" class="<?= $initialIsAdmin ? 'hidden' : 'inline-flex' ?> items-center gap-1.5 px-3.5 py-2 rounded-xl bg-cream hover:bg-sand/50 text-ink text-xs sm:text-sm font-semibold border border-goldborder transition cursor-pointer">
            <i class="fa-solid fa-lock text-goldtext"></i>
            <span>Área Admin</span>
          </button>
          <button type="button" id="btnLogoutAdmin" onclick="logoutAdmin()" class="<?= $initialIsAdmin ? 'inline-flex' : 'hidden' ?> items-center gap-1.5 px-3.5 py-2 rounded-xl bg-red-50 hover:bg-red-100 text-red-800 text-xs sm:text-sm font-semibold border border-red-200 transition cursor-pointer">
            <i class="fa-solid fa-right-from-bracket"></i>
            <span>Sair do Admin</span>
          </button>
        </div>
      </div>

      <!-- Linha 2: Navegação entre Abas -->
      <nav class="flex items-center gap-1 sm:gap-3 pt-2 overflow-x-auto">
        <button type="button" id="tab-biblio" onclick="switchTab('biblio')" class="px-4 py-2.5 text-sm font-semibold border-b-2 transition whitespace-nowrap flex items-center gap-2 cursor-pointer">
          <i class="fa-solid fa-book"></i>
          <span>BiblioDeka</span>
          <span id="badge-biblio" class="px-2 py-0.5 text-xs rounded-full bg-cream text-ink">0</span>
        </button>
        <button type="button" id="tab-filmo" onclick="switchTab('filmo')" class="px-4 py-2.5 text-sm font-semibold border-b-2 transition whitespace-nowrap flex items-center gap-2 cursor-pointer">
          <i class="fa-solid fa-clapperboard"></i>
          <span>FilmoDeka</span>
          <span id="badge-filmo" class="px-2 py-0.5 text-xs rounded-full bg-cream text-ink">0</span>
        </button>
        <button type="button" id="tab-stats" onclick="switchTab('stats')" class="px-4 py-2.5 text-sm font-semibold border-b-2 transition whitespace-nowrap flex items-center gap-2 cursor-pointer">
          <i class="fa-solid fa-chart-pie"></i>
          <span>Dashboard & Estatísticas</span>
        </button>
      </nav>
    </div>
  </header>

  <!-- ===================================================================== -->
  <!-- CONTEÚDO PRINCIPAL                                                    -->
  <!-- ===================================================================== -->
  <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">

    <?php if ($dbError !== null): ?>
      <div class="p-4 rounded-2xl bg-red-50 border border-red-200 text-red-900 text-xs space-y-1">
        <div class="font-bold flex items-center gap-2">
          <i class="fa-solid fa-triangle-exclamation"></i>
          <span>Não foi possível conectar ao banco MySQL</span>
        </div>
        <p>Verifique as constantes <code>DB_HOST</code>, <code>DB_NAME</code>, <code>DB_USER</code> e <code>DB_PASS</code> no topo do arquivo <code>index.php</code>.</p>
        <p class="font-mono text-[11px] text-red-700">Detalhe técnico: <?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
    <?php endif; ?>

    <!-- =================================================================== -->
    <!-- SEÇÃO: CATÁLOGO (BIBLIODEKA & FILMODEKA)                            -->
    <!-- =================================================================== -->
    <section id="catalogSection" class="space-y-5">
      <!-- Barra de Filtros e Visualização -->
      <div class="bg-cardbg p-4 sm:p-5 rounded-2xl border border-sand shadow-2xs space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
          <div class="sm:col-span-2 relative">
            <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-muted text-xs"></i>
            <input type="text" id="filterSearch" oninput="renderCatalog()" placeholder="Buscar título, autor, direção, canal, desafio..." class="w-full pl-9 pr-3.5 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine" />
          </div>
          <select id="filterStatus" onchange="renderCatalog()" class="px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine">
            <option value="">Todos os Status</option>
          </select>
          <select id="filterGenre" onchange="renderCatalog()" class="px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine">
            <option value="">Todos os Gêneros</option>
          </select>
          <select id="filterFormat" onchange="renderCatalog()" class="px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine">
            <option value="">Todos os Formatos</option>
          </select>
          <select id="filterChallenge" onchange="renderCatalog()" class="px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine">
            <option value="">Todos os Desafios</option>
          </select>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-sand/60">
          <div class="flex flex-wrap items-center gap-2.5 text-xs">
            <span id="catalogCounterText" class="font-bold text-ink">0 registros</span>
            <span class="text-sand">|</span>
            <label for="filterMinRating" class="text-muted">Nota mínima:</label>
            <select id="filterMinRating" onchange="renderCatalog()" class="px-2.5 py-1 rounded-lg bg-paper border border-sand text-xs focus:outline-none focus:border-wine">
              <option value="0">Todas</option>
              <option value="5">5 ★</option>
              <option value="4">4 ★ ou mais</option>
              <option value="3">3 ★ ou mais</option>
              <option value="2">2 ★ ou mais</option>
              <option value="1">1 ★ ou mais</option>
            </select>
            <span class="text-sand">|</span>
            <label for="filterAcervo" class="text-muted">Acervo:</label>
            <select id="filterAcervo" onchange="renderCatalog()" class="px-2.5 py-1 rounded-lg bg-paper border border-sand text-xs focus:outline-none focus:border-wine">
              <option value="">Todos</option>
              <option value="sim">Acervo Pessoal</option>
              <option value="nao">Fora do Acervo</option>
            </select>
            <button type="button" onclick="resetCatalogFilters()" class="text-wine hover:underline font-semibold ml-1 cursor-pointer">Limpar filtros</button>
          </div>

          <div class="flex items-center gap-2">
            <select id="sortOrder" onchange="renderCatalog()" class="px-2.5 py-1.5 rounded-xl bg-paper border border-sand text-xs font-medium focus:outline-none focus:border-wine">
              <option value="newest">Mais recentes</option>
              <option value="title">Ordem alfabética (A-Z)</option>
              <option value="rating">Maior nota</option>
              <option value="progress">Maior progresso (%)</option>
            </select>

            <div class="inline-flex p-0.5 rounded-xl bg-paper border border-sand">
              <button type="button" id="btnViewCards" onclick="setViewMode('cards')" class="px-2.5 py-1 rounded-lg text-xs font-bold bg-cardbg text-wine shadow-2xs transition cursor-pointer" title="Visualização em Cards">
                <i class="fa-solid fa-grip"></i>
              </button>
              <button type="button" id="btnViewTable" onclick="setViewMode('table')" class="px-2.5 py-1 rounded-lg text-xs font-medium text-muted hover:text-ink transition cursor-pointer" title="Visualização em Tabela">
                <i class="fa-solid fa-list"></i>
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Grade / Tabela de Resultados -->
      <div id="catalogContainer"></div>
    </section>

    <!-- =================================================================== -->
    <!-- SEÇÃO: DASHBOARD & ESTATÍSTICAS                                     -->
    <!-- =================================================================== -->
    <section id="statsSection" class="hidden space-y-6">
      <div class="bg-cardbg p-4 sm:p-5 rounded-2xl border border-goldborder shadow-2xs space-y-4">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
          <div>
            <h2 class="font-editorial text-xl font-bold text-ink">Panorama de Consumo Cultural</h2>
            <p class="text-xs text-muted">Filtre suas métricas por período (Data de Término / Assistido em) ou por desafio</p>
          </div>
          <div class="flex flex-wrap items-center gap-1.5">
            <button type="button" data-preset="all" onclick="setStatsPreset('all')" class="preset-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-wine text-white border border-wine transition cursor-pointer">Todo o período</button>
            <button type="button" data-preset="this_month" onclick="setStatsPreset('this_month')" class="preset-btn px-3 py-1.5 rounded-xl text-xs font-semibold bg-paper hover:bg-cream text-ink border border-sand transition cursor-pointer">Este mês</button>
            <button type="button" data-preset="last_30" onclick="setStatsPreset('last_30')" class="preset-btn px-3 py-1.5 rounded-xl text-xs font-semibold bg-paper hover:bg-cream text-ink border border-sand transition cursor-pointer">Últimos 30 dias</button>
            <button type="button" data-preset="last_90" onclick="setStatsPreset('last_90')" class="preset-btn px-3 py-1.5 rounded-xl text-xs font-semibold bg-paper hover:bg-cream text-ink border border-sand transition cursor-pointer">Últimos 3 meses</button>
            <button type="button" data-preset="this_year" onclick="setStatsPreset('this_year')" class="preset-btn px-3 py-1.5 rounded-xl text-xs font-semibold bg-paper hover:bg-cream text-ink border border-sand transition cursor-pointer">Este ano</button>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-3 border-t border-sand/60">
          <div>
            <label for="statsDateStart" class="block text-[11px] font-bold uppercase tracking-wide text-muted mb-1">Data Inicial</label>
            <input type="date" id="statsDateStart" onchange="onCustomStatsDateChange()" class="w-full px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine" />
          </div>
          <div>
            <label for="statsDateEnd" class="block text-[11px] font-bold uppercase tracking-wide text-muted mb-1">Data Final</label>
            <input type="date" id="statsDateEnd" onchange="onCustomStatsDateChange()" class="w-full px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine" />
          </div>
          <div>
            <label for="statsChallengeFilter" class="block text-[11px] font-bold uppercase tracking-wide text-muted mb-1">Filtrar por Desafio</label>
            <select id="statsChallengeFilter" onchange="renderDashboard()" class="w-full px-3 py-2 rounded-xl bg-paper border border-sand text-xs sm:text-sm focus:outline-none focus:border-wine">
              <option value="">Todos os Desafios</option>
            </select>
          </div>
        </div>
      </div>

      <div id="statsKpiGrid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4"></div>

      <div class="bg-cardbg p-5 rounded-2xl border border-sand shadow-2xs space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="font-editorial text-lg font-bold text-ink">Evolução Mensal de Consumo</h3>
            <p class="text-xs text-muted">Comparativo entre livros concluídos e obras audiovisuais assistidas</p>
          </div>
          <div class="flex items-center gap-4 text-xs font-semibold">
            <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded-xs bg-wine"></span> BiblioDeka</span>
            <span class="inline-flex items-center gap-1.5"><span class="w-3 h-3 rounded-xs bg-lavender"></span> FilmoDeka</span>
          </div>
        </div>
        <div id="monthlyChartContainer"></div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <div class="bg-cardbg p-5 rounded-2xl border border-sand shadow-2xs space-y-4">
          <h3 class="font-editorial text-lg font-bold text-ink">Gêneros Mais Consumidos</h3>
          <div id="genreStatsContainer" class="space-y-3"></div>
        </div>
        <div class="bg-cardbg p-5 rounded-2xl border border-sand shadow-2xs space-y-4">
          <h3 class="font-editorial text-lg font-bold text-ink">Progresso nos Desafios</h3>
          <div id="challengeStatsContainer" class="space-y-3"></div>
        </div>
      </div>
    </section>

  </main>

  <!-- ===================================================================== -->
  <!-- RODAPÉ                                                                -->
  <!-- ===================================================================== -->
  <footer class="bg-cardbg border-t border-sand py-4 mt-10">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-muted">
      <span class="font-editorial font-semibold text-ink">Listando Histórias — Curadoria Literária & Audiovisual</span>
      <span>Banco de dados relacional MySQL • Área administrativa protegida</span>
    </div>
  </footer>

  <!-- ===================================================================== -->
  <!-- MODAL DE LOGIN ADMINISTRATIVO                                         -->
  <!-- ===================================================================== -->
  <div id="loginModal" class="fixed inset-0 z-50 hidden bg-ink/40 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-cardbg w-full max-w-md rounded-2xl border border-goldborder shadow-xl overflow-hidden">
      <div class="px-6 py-4 bg-paper border-b border-sand flex items-center justify-between">
        <div>
          <h2 class="font-editorial text-xl font-bold text-ink">Acesso Administrativo</h2>
          <p class="text-xs text-muted">Informe a senha para habilitar cadastros, edições e importações</p>
        </div>
        <button type="button" onclick="closeLoginModal()" class="w-8 h-8 rounded-xl bg-white hover:bg-cream text-muted hover:text-ink border border-sand flex items-center justify-center transition cursor-pointer">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>
      <form onsubmit="submitAdminLogin(event)" class="p-6 space-y-4">
        <div>
          <label for="adminPasswordInput" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1.5">Senha de Administrador</label>
          <input type="password" id="adminPasswordInput" required placeholder="••••••••" class="w-full px-3.5 py-2.5 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
        </div>
        <div class="flex items-center justify-end gap-2.5 pt-2">
          <button type="button" onclick="closeLoginModal()" class="px-4 py-2 rounded-xl bg-paper hover:bg-cream text-ink text-xs font-semibold border border-sand transition cursor-pointer">Cancelar</button>
          <button type="submit" id="btnSubmitLogin" class="px-5 py-2 rounded-xl bg-wine hover:bg-winedark text-white text-xs font-semibold shadow-2xs transition cursor-pointer">
            <i class="fa-solid fa-unlock mr-1.5"></i>Entrar
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ===================================================================== -->
  <!-- MODAL DE CADASTRO / EDIÇÃO (SOMENTE ADMIN)                            -->
  <!-- ===================================================================== -->
  <div id="entryModal" class="fixed inset-0 z-50 hidden bg-ink/40 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5">
    <div class="bg-cardbg w-full max-w-3xl rounded-2xl border border-goldborder shadow-xl overflow-hidden flex flex-col max-h-[92vh]">
      <div class="px-6 py-4 bg-paper border-b border-sand flex items-center justify-between gap-3">
        <div>
          <h2 id="modalTitle" class="font-editorial text-xl font-bold text-ink">Novo Cadastro Cultural</h2>
          <p class="text-xs text-muted">Os dados serão gravados diretamente no banco MySQL</p>
        </div>
        <button type="button" onclick="closeEntryModal()" class="w-8 h-8 rounded-xl bg-white hover:bg-cream text-muted hover:text-ink border border-sand flex items-center justify-center transition cursor-pointer">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>

      <div id="modalTypeSwitcher" class="px-6 pt-3 bg-paper/60 border-b border-sand flex items-center gap-2">
        <button type="button" id="switchTypeBiblio" onclick="setModalCategory('biblio')" class="px-4 py-2 rounded-t-xl text-xs font-bold border-b-2 border-wine text-wine bg-white transition cursor-pointer">
          <i class="fa-solid fa-book-open mr-1.5"></i>BiblioDeka (Livro / Publicação)
        </button>
        <button type="button" id="switchTypeFilmo" onclick="setModalCategory('filmo')" class="px-4 py-2 rounded-t-xl text-xs font-medium border-b-2 border-transparent text-muted hover:text-ink transition cursor-pointer">
          <i class="fa-solid fa-film mr-1.5"></i>FilmoDeka (Filme / Série / Novela)
        </button>
      </div>

      <form id="entryForm" onsubmit="saveEntry(event)" class="p-6 overflow-y-auto space-y-5">
        <input type="hidden" id="entryId" />
        <input type="hidden" id="entryCategory" value="biblio" />
        <datalist id="listDesafios"></datalist>

        <!-- CAMPOS DO BIBLIODEKA -->
        <div id="fieldsBiblio" class="space-y-4">
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div class="sm:col-span-2">
              <label for="b_titulo" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Título *</label>
              <input type="text" id="b_titulo" placeholder="Ex.: Torto Arado" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="b_status" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Status</label>
              <select id="b_status" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
                <option value="Quero Ler">Quero Ler</option>
                <option value="Na Estante">Na Estante</option>
                <option value="Lendo">Lendo</option>
                <option value="Finalizado">Finalizado</option>
                <option value="Relendo">Relendo</option>
              </select>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label for="b_autor" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Autor(a)</label>
              <input type="text" id="b_autor" placeholder="Ex.: Itamar Vieira Junior" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="b_nacionalidade" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Nacionalidade / Literatura</label>
              <input type="text" id="b_nacionalidade" list="listNacionalidades" placeholder="Ex.: Literatura Brasileira..." class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
              <datalist id="listNacionalidades">
                <option value="Literatura Brasileira"></option>
                <option value="Literatura Japonesa"></option>
                <option value="Literatura Norte-Americana"></option>
                <option value="Literatura Inglesa"></option>
                <option value="Literatura Francesa"></option>
                <option value="Literatura Latino-Americana"></option>
                <option value="Literatura Portuguesa"></option>
                <option value="Literatura Africana"></option>
              </datalist>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label for="b_genero_textual" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Gênero Textual</label>
              <input type="text" id="b_genero_textual" list="listGenTextual" value="Romance" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
              <datalist id="listGenTextual">
                <option value="Romance"></option>
                <option value="Biografia"></option>
                <option value="Conto"></option>
                <option value="Crítica Literária"></option>
                <option value="Crônica"></option>
                <option value="Drama"></option>
                <option value="Ensaio"></option>
                <option value="Novela"></option>
                <option value="Poesia"></option>
                <option value="HQ / Mangá"></option>
              </datalist>
            </div>
            <div>
              <label for="b_genero_tematico" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Gênero Temático</label>
              <input type="text" id="b_genero_tematico" list="listGenTematico" value="Drama" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
              <datalist id="listGenTematico">
                <option value="Não-ficção"></option>
                <option value="Ação"></option>
                <option value="Aventura"></option>
                <option value="Comédia"></option>
                <option value="Drama"></option>
                <option value="Fantasia"></option>
                <option value="Ficção Científica"></option>
                <option value="Policial"></option>
                <option value="Suspense / Thriller"></option>
                <option value="Terror"></option>
              </datalist>
            </div>
            <div>
              <label for="b_formato" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Formato</label>
              <select id="b_formato" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
                <option value="paperback">paperback</option>
                <option value="hardcover">hardcover</option>
                <option value="e-book">e-book</option>
                <option value="audiobook">audiobook</option>
              </select>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label for="b_data_inicio" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Data de Início</label>
              <input type="date" id="b_data_inicio" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="b_data_termino" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Data de Término</label>
              <input type="date" id="b_data_termino" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Nota (1 a 5)</label>
              <div class="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-paper border border-sand">
                <div id="b_stars_widget" class="flex items-center gap-1 text-base"></div>
                <input type="number" id="b_nota" min="0" max="5" step="0.5" value="0" oninput="syncRatingFromInput('b')" class="w-12 text-center text-xs font-bold bg-white border border-sand rounded-lg py-1 focus:outline-none focus:border-wine" />
                <button type="button" onclick="setRatingValue('b', 0)" class="text-[11px] text-muted hover:text-wine cursor-pointer">Limpar</button>
              </div>
            </div>
          </div>

          <div class="p-4 rounded-2xl bg-paper border border-sand space-y-3">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label for="b_total_paginas" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Total de Páginas</label>
                <input type="number" id="b_total_paginas" min="0" value="0" oninput="updateBookmarkPreview()" class="w-full px-3.5 py-2 rounded-xl bg-white border border-sand text-sm focus:outline-none focus:border-wine" />
              </div>
              <div>
                <label for="b_paginas_lidas" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Páginas Lidas</label>
                <input type="number" id="b_paginas_lidas" min="0" value="0" oninput="updateBookmarkPreview()" class="w-full px-3.5 py-2 rounded-xl bg-white border border-sand text-sm focus:outline-none focus:border-wine" />
              </div>
            </div>
            <div class="space-y-1">
              <div class="flex justify-between text-xs">
                <span class="font-medium text-muted">Bookmark calculado automaticamente:</span>
                <span id="b_bookmark_text" class="font-bold text-wine">0/0 páginas (0%)</span>
              </div>
              <div class="w-full h-2 rounded-full bg-sand overflow-hidden">
                <div id="b_bookmark_bar" class="h-full bg-wine transition-all" style="width: 0%"></div>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label for="b_desafio" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Desafio</label>
              <input type="text" id="b_desafio" list="listDesafios" placeholder="Ex.: Livros em Cartaz - Temporada 5" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="b_link" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Link (Resenha, Vídeo, Skoob...)</label>
              <input type="url" id="b_link" placeholder="https://..." class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
          </div>

          <label class="flex items-center gap-3 p-3.5 rounded-2xl bg-paper border border-goldborder/80 hover:border-wine/50 transition cursor-pointer select-none">
            <input type="checkbox" id="b_acervo_pessoal" class="w-4 h-4 rounded accent-wine cursor-pointer" />
            <div class="text-xs">
              <span class="font-bold text-ink"><i class="fa-solid fa-bookmark text-goldtext mr-1.5"></i>Faz parte do meu acervo pessoal</span>
              <span class="block text-[11px] text-muted">Exemplar físico ou digital próprio na coleção pessoal</span>
            </div>
          </label>
        </div>

        <!-- CAMPOS DO FILMODEKA -->
        <div id="fieldsFilmo" class="hidden space-y-4">
          <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
            <div class="sm:col-span-2">
              <label for="f_titulo" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Título *</label>
              <input type="text" id="f_titulo" placeholder="Ex.: Ainda Estou Aqui" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="f_tipo" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Tipo</label>
              <select id="f_tipo" onchange="onFilmoTypeChange()" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
                <option value="Longa Metragem">Longa Metragem</option>
                <option value="Longa Metragem de Animação">Longa Metragem de Animação</option>
                <option value="Série">Série</option>
                <option value="Minissérie">Minissérie</option>
                <option value="Novela">Novela</option>
                <option value="Documentário">Documentário</option>
                <option value="Curta-Metragem">Curta-Metragem</option>
                <option value="Especial">Especial</option>
              </select>
            </div>
            <div>
              <label for="f_ano" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Ano de Estreia</label>
              <input type="number" id="f_ano" min="1888" max="2035" placeholder="2024" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label for="f_status" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Status</label>
              <select id="f_status" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
                <option value="Quero Ver">Quero Ver</option>
                <option value="Na Estante">Na Estante</option>
                <option value="Visto">Visto</option>
                <option value="Revisto">Revisto</option>
              </select>
            </div>
            <div>
              <label for="f_assistido_em" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Assistido em</label>
              <input type="date" id="f_assistido_em" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Nota (1 a 5)</label>
              <div class="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-paper border border-sand">
                <div id="f_stars_widget" class="flex items-center gap-1 text-base"></div>
                <input type="number" id="f_nota" min="0" max="5" step="0.5" value="0" oninput="syncRatingFromInput('f')" class="w-12 text-center text-xs font-bold bg-white border border-sand rounded-lg py-1 focus:outline-none focus:border-wine" />
                <button type="button" onclick="setRatingValue('f', 0)" class="text-[11px] text-muted hover:text-wine cursor-pointer">Limpar</button>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label for="f_genero" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Gênero Principal</label>
              <input type="text" id="f_genero" list="listGenTematico" value="Drama" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="f_formato" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Formato</label>
              <select id="f_formato" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
                <option value="Streaming">Streaming</option>
                <option value="Cinema">Cinema</option>
                <option value="TV Aberta">TV Aberta</option>
                <option value="TV à Cabo">TV à Cabo</option>
                <option value="Cabine de Imprensa">Cabine de Imprensa</option>
                <option value="DVD">DVD</option>
                <option value="Blu-ray">Blu-ray</option>
                <option value="VHS">VHS</option>
                <option value="File">File</option>
              </select>
            </div>
            <div>
              <label for="f_canal" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Canal / Plataforma</label>
              <input type="text" id="f_canal" list="listCanais" placeholder="Ex.: Netflix, Rede Globo, HBO..." class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
              <datalist id="listCanais">
                <option value="Netflix"></option>
                <option value="Prime Video"></option>
                <option value="Max / HBO"></option>
                <option value="Disney+"></option>
                <option value="Apple TV+"></option>
                <option value="Globoplay"></option>
                <option value="Rede Globo"></option>
                <option value="MUBI"></option>
                <option value="Cinema"></option>
              </datalist>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label for="f_direcao" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Direção</label>
              <input type="text" id="f_direcao" placeholder="Ex.: Walter Salles" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="f_roteiro" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Roteiro</label>
              <input type="text" id="f_roteiro" placeholder="Ex.: Murilo Hauser, Heitor Lorega" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
          </div>

          <div class="p-4 rounded-2xl bg-paper border border-sand space-y-3">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
              <div>
                <label for="f_temporada" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Temporada</label>
                <input type="text" id="f_temporada" placeholder="Ex.: Temporada 1 ou Única" class="w-full px-3.5 py-2 rounded-xl bg-white border border-sand text-sm focus:outline-none focus:border-wine" />
              </div>
              <div>
                <label for="f_total_episodios" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Total de Episódios</label>
                <input type="number" id="f_total_episodios" min="0" value="0" oninput="updateWatchedPreview()" class="w-full px-3.5 py-2 rounded-xl bg-white border border-sand text-sm focus:outline-none focus:border-wine" />
              </div>
              <div>
                <label for="f_episodios_vistos" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Episódios Vistos</label>
                <input type="number" id="f_episodios_vistos" min="0" value="0" oninput="updateWatchedPreview()" class="w-full px-3.5 py-2 rounded-xl bg-white border border-sand text-sm focus:outline-none focus:border-wine" />
              </div>
            </div>
            <div class="space-y-1">
              <div class="flex justify-between text-xs">
                <span class="font-medium text-muted">Total Assistido calculado automaticamente:</span>
                <span id="f_watched_text" class="font-bold text-terracotta">Oculto no card (0 episódios)</span>
              </div>
              <div class="w-full h-2 rounded-full bg-sand overflow-hidden">
                <div id="f_watched_bar" class="h-full bg-terracotta transition-all" style="width: 0%"></div>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label for="f_desafio" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Desafio</label>
              <input type="text" id="f_desafio" list="listDesafios" placeholder="Ex.: Livros em Cartaz - Temporada 5" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
            <div>
              <label for="f_link" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Link (Resenha, Letterboxd, Vídeo...)</label>
              <input type="url" id="f_link" placeholder="https://..." class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine" />
            </div>
          </div>

          <label class="flex items-center gap-3 p-3.5 rounded-2xl bg-paper border border-goldborder/80 hover:border-wine/50 transition cursor-pointer select-none">
            <input type="checkbox" id="f_acervo_pessoal" class="w-4 h-4 rounded accent-wine cursor-pointer" />
            <div class="text-xs">
              <span class="font-bold text-ink"><i class="fa-solid fa-bookmark text-goldtext mr-1.5"></i>Faz parte do meu acervo pessoal</span>
              <span class="block text-[11px] text-muted">Mídia física (DVD/Blu-ray/VHS) ou arquivo próprio na coleção pessoal</span>
            </div>
          </label>
        </div>

        <div class="pt-4 border-t border-sand flex items-center justify-end gap-3">
          <button type="button" onclick="closeEntryModal()" class="px-4 py-2.5 rounded-xl bg-paper hover:bg-cream text-ink text-xs sm:text-sm font-semibold border border-sand transition cursor-pointer">
            Cancelar
          </button>
          <button type="submit" id="btnSaveEntry" class="px-5 py-2.5 rounded-xl bg-wine hover:bg-winedark text-white text-xs sm:text-sm font-semibold shadow-xs transition cursor-pointer">
            <i class="fa-solid fa-check mr-1.5"></i>Salvar no MySQL
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ===================================================================== -->
  <!-- MODAL UNIFICADO: EXPORTAR (JSON / CSV)                                -->
  <!-- ===================================================================== -->
  <div id="exportModal" class="fixed inset-0 z-50 hidden bg-ink/40 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5">
    <div class="bg-cardbg w-full max-w-lg rounded-2xl border border-goldborder shadow-xl overflow-hidden flex flex-col">
      <div class="px-6 py-4 bg-paper border-b border-sand flex items-center justify-between gap-3">
        <div>
          <h2 class="font-editorial text-xl font-bold text-ink">Exportar Acervo</h2>
          <p class="text-xs text-muted">Escolha o formato e o escopo do arquivo para download</p>
        </div>
        <button type="button" onclick="closeExportModal()" class="w-8 h-8 rounded-xl bg-cardbg hover:bg-cream text-muted hover:text-ink border border-sand flex items-center justify-center transition cursor-pointer">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>

      <div class="p-6 space-y-4">
        <div class="space-y-2">
          <label class="block text-xs font-semibold uppercase tracking-wide text-ink">Formato de Saída</label>
          <div class="grid grid-cols-2 gap-3">
            <label class="flex items-start gap-2.5 p-3.5 rounded-2xl bg-paper border border-sand cursor-pointer has-[:checked]:border-wine has-[:checked]:bg-cream/60">
              <input type="radio" name="exportFormatRadio" value="json" checked onchange="toggleExportScopeVisibility()" class="mt-0.5 accent-wine" />
              <div>
                <div class="text-xs font-bold text-ink">Backup JSON (.json)</div>
                <div class="text-[11px] text-muted">Acervo completo (BiblioDeka + FilmoDeka)</div>
              </div>
            </label>
            <label class="flex items-start gap-2.5 p-3.5 rounded-2xl bg-paper border border-sand cursor-pointer has-[:checked]:border-wine has-[:checked]:bg-cream/60">
              <input type="radio" name="exportFormatRadio" value="csv" onchange="toggleExportScopeVisibility()" class="mt-0.5 accent-wine" />
              <div>
                <div class="text-xs font-bold text-ink">Planilha CSV (.csv)</div>
                <div class="text-[11px] text-muted">Compatível com Excel e Google Sheets</div>
              </div>
            </label>
          </div>
        </div>

        <div id="exportCsvScopeBox" class="hidden space-y-1.5">
          <label for="exportCsvTarget" class="block text-xs font-semibold uppercase tracking-wide text-ink">Qual lista exportar em CSV?</label>
          <select id="exportCsvTarget" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
            <option value="biblio">BiblioDeka (Livros & Publicações)</option>
            <option value="filmo">FilmoDeka (Filmes, Séries & Novelas)</option>
          </select>
        </div>

        <div class="pt-4 border-t border-sand flex items-center justify-end gap-3">
          <button type="button" onclick="closeExportModal()" class="px-4 py-2 rounded-xl bg-paper hover:bg-cream text-ink text-xs font-semibold border border-sand transition cursor-pointer">
            Cancelar
          </button>
          <button type="button" onclick="executeUnifiedExport()" class="px-5 py-2 rounded-xl bg-wine hover:bg-winedark text-white text-xs font-semibold shadow-2xs transition cursor-pointer">
            <i class="fa-solid fa-download mr-1.5"></i>Baixar Arquivo
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- ===================================================================== -->
  <!-- MODAL UNIFICADO: IMPORTAR (SOMENTE ADMIN)                             -->
  <!-- ===================================================================== -->
  <div id="unifiedImportModal" class="fixed inset-0 z-50 hidden bg-ink/40 backdrop-blur-xs flex items-center justify-center p-3 sm:p-5">
    <div class="bg-cardbg w-full max-w-2xl rounded-2xl border border-goldborder shadow-xl overflow-hidden flex flex-col max-h-[92vh]">
      <div class="px-6 py-4 bg-paper border-b border-sand flex items-center justify-between gap-3">
        <div>
          <h2 class="font-editorial text-xl font-bold text-ink">Importar Registros para o MySQL</h2>
          <p class="text-xs text-muted">Carregue uma planilha .CSV ou um backup .JSON anterior</p>
        </div>
        <button type="button" onclick="closeUnifiedImportModal()" class="w-8 h-8 rounded-xl bg-cardbg hover:bg-cream text-muted hover:text-ink border border-sand flex items-center justify-center transition cursor-pointer">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>

      <div class="px-6 pt-3 bg-paper/70 border-b border-sand flex items-center gap-2">
        <button type="button" id="impTabCsv" onclick="switchImportTab('csv')" class="px-4 py-2 rounded-t-xl text-xs font-bold border-b-2 border-wine text-wine bg-cardbg transition cursor-pointer">
          <i class="fa-solid fa-file-csv mr-1.5"></i>Planilha CSV (.csv)
        </button>
        <button type="button" id="impTabJson" onclick="switchImportTab('json')" class="px-4 py-2 rounded-t-xl text-xs font-medium border-b-2 border-transparent text-muted hover:text-ink transition cursor-pointer">
          <i class="fa-solid fa-file-code mr-1.5"></i>Backup JSON (.json)
        </button>
      </div>

      <!-- Painel CSV -->
      <div id="importPanelCsv" class="p-6 overflow-y-auto space-y-5">
        <div class="p-4 rounded-2xl bg-paper border border-goldborder space-y-2.5">
          <div class="flex items-center gap-2 text-xs font-bold text-ink">
            <i class="fa-solid fa-file-arrow-down text-goldtext"></i>
            <span>Modelos padrão de planilha (UTF-8 com BOM):</span>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" onclick="downloadCsvTemplate('biblio')" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-cardbg hover:bg-cream text-wine text-xs font-semibold border border-sand transition cursor-pointer">
              <i class="fa-solid fa-book"></i> Modelo CSV BiblioDeka
            </button>
            <button type="button" onclick="downloadCsvTemplate('filmo')" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-cardbg hover:bg-cream text-ink text-xs font-semibold border border-sand transition cursor-pointer">
              <i class="fa-solid fa-film"></i> Modelo CSV FilmoDeka
            </button>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="csvTargetCategory" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Destino da Importação</label>
            <select id="csvTargetCategory" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
              <option value="auto">Detectar automaticamente (pelas colunas)</option>
              <option value="biblio">BiblioDeka (Livros & Publicações)</option>
              <option value="filmo">FilmoDeka (Filmes, Séries & Novelas)</option>
            </select>
          </div>
          <div>
            <label for="csvImportMode" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Modo de Importação</label>
            <select id="csvImportMode" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
              <option value="merge">Mesclar ao banco atual (adicionar novos)</option>
              <option value="replace">Substituir a tabela selecionada</option>
            </select>
          </div>
        </div>

        <div class="space-y-2">
          <label for="csvFileInput" class="block text-xs font-semibold uppercase tracking-wide text-ink">Selecione o arquivo .csv</label>
          <input type="file" id="csvFileInput" accept=".csv,text/csv" onchange="previewCsvFile(event)" class="w-full px-3.5 py-2.5 rounded-xl bg-paper border border-sand text-xs file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-wine file:text-white hover:file:bg-winedark cursor-pointer" />
          <p class="text-[11px] text-muted">Aceita separador ponto e vírgula (<code>;</code>) ou vírgula (<code>,</code>), com ou sem acentos nos cabeçalhos.</p>
        </div>

        <div id="csvPreviewBox" class="hidden p-3.5 rounded-2xl bg-emerald-50/70 border border-emerald-200 text-xs text-emerald-950 space-y-1"></div>

        <div class="pt-4 border-t border-sand flex items-center justify-end gap-3">
          <button type="button" onclick="closeUnifiedImportModal()" class="px-4 py-2 rounded-xl bg-paper hover:bg-cream text-ink text-xs font-semibold border border-sand transition cursor-pointer">
            Cancelar
          </button>
          <button type="button" onclick="executeCsvImport()" class="px-5 py-2 rounded-xl bg-wine hover:bg-winedark text-white text-xs font-semibold shadow-2xs transition cursor-pointer">
            <i class="fa-solid fa-file-import mr-1.5"></i>Importar CSV
          </button>
        </div>
      </div>

      <!-- Painel JSON -->
      <div id="importPanelJson" class="hidden p-6 overflow-y-auto space-y-5">
        <div class="p-4 rounded-2xl bg-paper border border-goldborder text-xs text-muted space-y-1">
          <p class="font-bold text-ink">Migrar / Restaurar arquivo JSON</p>
          <p>Permite enviar seu arquivo <code>acervo_deka.json</code> da versão local diretamente para as tabelas MySQL.</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div class="sm:col-span-2">
            <label for="jsonImportMode" class="block text-xs font-semibold uppercase tracking-wide text-ink mb-1">Modo de Importação JSON</label>
            <select id="jsonImportMode" class="w-full px-3.5 py-2 rounded-xl bg-paper border border-sand text-sm focus:outline-none focus:border-wine">
              <option value="merge">Mesclar ao banco atual (manter registros existentes)</option>
              <option value="replace">Substituir completamente o banco atual</option>
            </select>
          </div>
        </div>

        <div class="space-y-2">
          <label for="jsonImportInput" class="block text-xs font-semibold uppercase tracking-wide text-ink">Selecione o arquivo .json</label>
          <input type="file" id="jsonImportInput" accept=".json,application/json" class="w-full px-3.5 py-2.5 rounded-xl bg-paper border border-sand text-xs file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-wine file:text-white hover:file:bg-winedark cursor-pointer" />
        </div>

        <div class="pt-4 border-t border-sand flex items-center justify-end gap-3">
          <button type="button" onclick="closeUnifiedImportModal()" class="px-4 py-2 rounded-xl bg-paper hover:bg-cream text-ink text-xs font-semibold border border-sand transition cursor-pointer">
            Cancelar
          </button>
          <button type="button" onclick="executeJsonImportFromModal()" class="px-5 py-2 rounded-xl bg-wine hover:bg-winedark text-white text-xs font-semibold shadow-2xs transition cursor-pointer">
            <i class="fa-solid fa-upload mr-1.5"></i>Importar JSON
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- ===================================================================== -->
  <!-- MODAL DE CONFIRMAÇÃO DE EXCLUSÃO                                      -->
  <!-- ===================================================================== -->
  <div id="confirmModal" class="fixed inset-0 z-50 hidden bg-ink/40 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-cardbg w-full max-w-md rounded-2xl border border-goldborder p-6 shadow-xl space-y-4">
      <div class="flex items-start gap-3">
        <div class="w-10 h-10 rounded-xl bg-red-50 text-red-700 border border-red-200 flex items-center justify-center shrink-0">
          <i class="fa-solid fa-trash-can"></i>
        </div>
        <div>
          <h3 class="font-editorial text-lg font-bold text-ink">Excluir registro?</h3>
          <p id="confirmMessage" class="text-xs text-muted mt-1">Essa ação removerá o item do banco MySQL permanentemente.</p>
        </div>
      </div>
      <div class="flex items-center justify-end gap-2.5 pt-2">
        <button type="button" onclick="closeConfirmModal()" class="px-4 py-2 rounded-xl bg-paper hover:bg-cream text-ink text-xs font-semibold border border-sand transition cursor-pointer">Cancelar</button>
        <button type="button" id="confirmDeleteBtn" class="px-4 py-2 rounded-xl bg-red-700 hover:bg-red-800 text-white text-xs font-semibold transition cursor-pointer">Sim, excluir</button>
      </div>
    </div>
  </div>

  <!-- Contêiner de Notificações Toast -->
  <div id="toastContainer" class="fixed bottom-4 right-4 z-50 flex flex-col gap-2 pointer-events-none"></div>

  <script>
    // =========================================================================
    // ESTADO INICIAL HIDRATADO PELO PHP / MYSQL
    // =========================================================================
    const state = {
      activeTab: 'biblio',
      viewMode: 'cards',
      isAdmin: <?= $initialIsAdmin ? 'true' : 'false' ?>,
      csrf: <?= json_encode($csrfToken) ?>,
      bibliodeka: <?= json_encode($initialBooks, JSON_UNESCAPED_UNICODE) ?>,
      filmodeka: <?= json_encode($initialMovies, JSON_UNESCAPED_UNICODE) ?>,
      statsPreset: 'all'
    };

    window.addEventListener('DOMContentLoaded', () => {
      renderStarWidgets();
      syncAdminUI();
      updateTabBadges();
      refreshChallengeSuggestions();
      switchTab('biblio');
    });

    // =========================================================================
    // COMUNICAÇÃO COM A API PHP / MYSQL
    // =========================================================================
    async function apiRequest(action, payload = null) {
      const opts = {
        method: payload !== null ? 'POST' : 'GET',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': state.csrf
        }
      };
      if (payload !== null) {
        opts.body = JSON.stringify(payload);
      }
      const res = await fetch(`?api=${encodeURIComponent(action)}`, opts);
      const data = await res.json();
      if (!res.ok || !data.ok) {
        throw new Error(data.error || 'Falha na comunicação com o servidor.');
      }
      return data;
    }

    async function reloadFromDatabase() {
      const data = await apiRequest('list');
      state.isAdmin = Boolean(data.isAdmin);
      if (data.csrf) state.csrf = data.csrf;
      state.bibliodeka = data.bibliodeka || [];
      state.filmodeka = data.filmodeka || [];
      syncAdminUI();
      refreshActiveView();
    }

    // =========================================================================
    // AUTENTICAÇÃO ADMINISTRATIVA
    // =========================================================================
    function syncAdminUI() {
      const admin = state.isAdmin;
      document.getElementById('adminBadgeHeader')?.classList.toggle('hidden', !admin);
      const toolbar = document.getElementById('adminToolbar');
      if (toolbar) {
        toolbar.classList.toggle('hidden', !admin);
        toolbar.classList.toggle('flex', admin);
      }
      const btnLogin = document.getElementById('btnOpenLogin');
      const btnLogout = document.getElementById('btnLogoutAdmin');
      if (btnLogin) {
        btnLogin.classList.toggle('hidden', admin);
        btnLogin.classList.toggle('inline-flex', !admin);
      }
      if (btnLogout) {
        btnLogout.classList.toggle('hidden', !admin);
        btnLogout.classList.toggle('inline-flex', admin);
      }
    }

    function openLoginModal() {
      const input = document.getElementById('adminPasswordInput');
      if (input) input.value = '';
      document.getElementById('loginModal').classList.remove('hidden');
      setTimeout(() => input?.focus(), 60);
    }

    function closeLoginModal() {
      document.getElementById('loginModal').classList.add('hidden');
    }

    async function submitAdminLogin(event) {
      event.preventDefault();
      const password = document.getElementById('adminPasswordInput').value;
      try {
        const res = await apiRequest('login', { password });
        state.isAdmin = true;
        if (res.csrf) state.csrf = res.csrf;
        syncAdminUI();
        closeLoginModal();
        refreshActiveView();
        showToast('Área administrativa desbloqueada!', 'success');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    async function logoutAdmin() {
      try {
        await apiRequest('logout', {});
        state.isAdmin = false;
        syncAdminUI();
        refreshActiveView();
        showToast('Sessão administrativa encerrada.', 'info');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    // =========================================================================
    // NAVEGAÇÃO ENTRE ABAS & VISUALIZAÇÃO
    // =========================================================================
    function switchTab(tab) {
      state.activeTab = tab;
      ['biblio', 'filmo', 'stats'].forEach(t => {
        const btn = document.getElementById(`tab-${t}`);
        if (!btn) return;
        btn.className = (t === tab)
          ? 'px-4 py-2.5 text-sm font-bold border-b-2 border-wine text-wine transition whitespace-nowrap flex items-center gap-2 cursor-pointer'
          : 'px-4 py-2.5 text-sm font-medium border-b-2 border-transparent text-muted hover:text-ink transition whitespace-nowrap flex items-center gap-2 cursor-pointer';
      });

      const catalogSec = document.getElementById('catalogSection');
      const statsSec = document.getElementById('statsSection');

      if (tab === 'stats') {
        catalogSec.classList.add('hidden');
        statsSec.classList.remove('hidden');
        populateStatsChallengeFilter();
        renderDashboard();
      } else {
        statsSec.classList.add('hidden');
        catalogSec.classList.remove('hidden');
        populateCatalogFilterOptions();
        renderCatalog();
      }
    }

    function refreshActiveView() {
      updateTabBadges();
      refreshChallengeSuggestions();
      if (state.activeTab === 'stats') {
        populateStatsChallengeFilter();
        renderDashboard();
      } else {
        populateCatalogFilterOptions();
        renderCatalog();
      }
    }

    function setViewMode(mode) {
      state.viewMode = mode;
      const btnCards = document.getElementById('btnViewCards');
      const btnTable = document.getElementById('btnViewTable');
      if (mode === 'cards') {
        btnCards.className = 'px-2.5 py-1 rounded-lg text-xs font-bold bg-cardbg text-wine shadow-2xs transition cursor-pointer';
        btnTable.className = 'px-2.5 py-1 rounded-lg text-xs font-medium text-muted hover:text-ink transition cursor-pointer';
      } else {
        btnTable.className = 'px-2.5 py-1 rounded-lg text-xs font-bold bg-cardbg text-wine shadow-2xs transition cursor-pointer';
        btnCards.className = 'px-2.5 py-1 rounded-lg text-xs font-medium text-muted hover:text-ink transition cursor-pointer';
      }
      renderCatalog();
    }

    function updateTabBadges() {
      const bEl = document.getElementById('badge-biblio');
      const fEl = document.getElementById('badge-filmo');
      if (bEl) bEl.textContent = state.bibliodeka.length;
      if (fEl) fEl.textContent = state.filmodeka.length;
    }

    function refreshChallengeSuggestions() {
      const dl = document.getElementById('listDesafios');
      if (!dl) return;
      const challenges = new Set();
      [...state.bibliodeka, ...state.filmodeka].forEach(item => {
        if (item.desafio && item.desafio.trim()) challenges.add(item.desafio.trim());
      });
      dl.innerHTML = Array.from(challenges).sort().map(c => `<option value="${escapeHtml(c)}"></option>`).join('');
    }

    // =========================================================================
    // FILTROS & RENDERIZAÇÃO DO CATÁLOGO
    // =========================================================================
    function populateCatalogFilterOptions() {
      const isBiblio = state.activeTab === 'biblio';
      const list = isBiblio ? state.bibliodeka : state.filmodeka;

      const statusSel = document.getElementById('filterStatus');
      const genreSel = document.getElementById('filterGenre');
      const formatSel = document.getElementById('filterFormat');
      const challSel = document.getElementById('filterChallenge');

      const statuses = isBiblio
        ? ['Quero Ler', 'Na Estante', 'Lendo', 'Finalizado', 'Relendo']
        : ['Quero Ver', 'Na Estante', 'Visto', 'Revisto'];

      const genres = new Set();
      const formats = new Set();
      const challenges = new Set();

      list.forEach(item => {
        if (isBiblio) {
          if (item.genero_textual) genres.add(item.genero_textual);
          if (item.genero_tematico) genres.add(item.genero_tematico);
        } else {
          if (item.genero) genres.add(item.genero);
        }
        if (item.formato) formats.add(item.formato);
        if (item.desafio) challenges.add(item.desafio);
      });

      statusSel.innerHTML = `<option value="">Todos os Status</option>` + statuses.map(s => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('');
      genreSel.innerHTML = `<option value="">Todos os Gêneros</option>` + Array.from(genres).sort().map(g => `<option value="${escapeHtml(g)}">${escapeHtml(g)}</option>`).join('');
      formatSel.innerHTML = `<option value="">Todos os Formatos</option>` + Array.from(formats).sort().map(f => `<option value="${escapeHtml(f)}">${escapeHtml(f)}</option>`).join('');
      challSel.innerHTML = `<option value="">Todos os Desafios</option>` + Array.from(challenges).sort().map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
    }

    function resetCatalogFilters() {
      document.getElementById('filterSearch').value = '';
      document.getElementById('filterStatus').value = '';
      document.getElementById('filterGenre').value = '';
      document.getElementById('filterFormat').value = '';
      document.getElementById('filterChallenge').value = '';
      document.getElementById('filterMinRating').value = '0';
      document.getElementById('filterAcervo').value = '';
      document.getElementById('sortOrder').value = 'newest';
      renderCatalog();
    }

    function getFilteredItems() {
      const isBiblio = state.activeTab === 'biblio';
      const list = isBiblio ? [...state.bibliodeka] : [...state.filmodeka];
      const q = (document.getElementById('filterSearch')?.value || '').trim().toLowerCase();
      const status = document.getElementById('filterStatus')?.value || '';
      const genre = document.getElementById('filterGenre')?.value || '';
      const format = document.getElementById('filterFormat')?.value || '';
      const challenge = document.getElementById('filterChallenge')?.value || '';
      const minRating = parseFloat(document.getElementById('filterMinRating')?.value || '0') || 0;
      const acervoFilter = document.getElementById('filterAcervo')?.value || '';
      const sort = document.getElementById('sortOrder')?.value || 'newest';

      const filtered = list.filter(item => {
        if (status && item.status !== status) return false;
        if (format && item.formato !== format) return false;
        if (challenge && item.desafio !== challenge) return false;
        if (minRating > 0 && (parseFloat(item.nota) || 0) < minRating) return false;
        if (acervoFilter === 'sim' && !item.acervo_pessoal) return false;
        if (acervoFilter === 'nao' && item.acervo_pessoal) return false;
        if (genre) {
          if (isBiblio) {
            if (item.genero_textual !== genre && item.genero_tematico !== genre) return false;
          } else if (item.genero !== genre) {
            return false;
          }
        }
        if (q) {
          const hay = isBiblio
            ? [item.titulo, item.autor, item.nacionalidade, item.genero_textual, item.genero_tematico, item.desafio].join(' ').toLowerCase()
            : [item.titulo, item.direcao, item.roteiro, item.canal, item.genero, item.tipo, item.desafio].join(' ').toLowerCase();
          if (!hay.includes(q)) return false;
        }
        return true;
      });

      filtered.sort((a, b) => {
        if (sort === 'title') return (a.titulo || '').localeCompare(b.titulo || '', 'pt-BR');
        if (sort === 'rating') return (parseFloat(b.nota) || 0) - (parseFloat(a.nota) || 0);
        if (sort === 'progress') {
          const pA = isBiblio
            ? ((parseInt(a.total_paginas) || 0) > 0 ? (parseInt(a.paginas_lidas) || 0) / parseInt(a.total_paginas) : 0)
            : ((parseInt(a.total_episodios) || 0) > 0 ? (parseInt(a.episodios_vistos) || 0) / parseInt(a.total_episodios) : 0);
          const pB = isBiblio
            ? ((parseInt(b.total_paginas) || 0) > 0 ? (parseInt(b.paginas_lidas) || 0) / parseInt(b.total_paginas) : 0)
            : ((parseInt(b.total_episodios) || 0) > 0 ? (parseInt(b.episodios_vistos) || 0) / parseInt(b.total_episodios) : 0);
          return pB - pA;
        }
        return (parseInt(b.id) || 0) - (parseInt(a.id) || 0);
      });

      return filtered;
    }

    function renderCatalog() {
      const container = document.getElementById('catalogContainer');
      const counter = document.getElementById('catalogCounterText');
      if (!container) return;

      const isBiblio = state.activeTab === 'biblio';
      const items = getFilteredItems();
      if (counter) counter.textContent = `${items.length} registro${items.length === 1 ? '' : 's'}`;

      if (!items.length) {
        container.innerHTML = `
          <div class="bg-cardbg rounded-2xl border border-sand p-10 text-center space-y-3">
            <div class="w-12 h-12 rounded-full bg-cream text-wine mx-auto flex items-center justify-center text-lg">
              <i class="fa-solid ${isBiblio ? 'fa-book-open' : 'fa-film'}"></i>
            </div>
            <h3 class="font-editorial text-lg font-bold text-ink">Nenhum item encontrado</h3>
            <p class="text-xs text-muted max-w-md mx-auto">Ajuste os filtros acima${state.isAdmin ? ' ou cadastre um novo registro.' : '.'}</p>
            ${state.isAdmin ? `
              <button type="button" onclick="openEntryModal('${isBiblio ? 'biblio' : 'filmo'}')" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-wine hover:bg-winedark text-white text-xs font-semibold transition cursor-pointer">
                <i class="fa-solid fa-plus"></i> Cadastrar agora
              </button>
            ` : ''}
          </div>
        `;
        return;
      }

      if (state.viewMode === 'table') {
        renderCatalogTable(container, items, isBiblio);
      } else {
        renderCatalogCards(container, items, isBiblio);
      }
    }

    function getStatusBadgeClass(status) {
      const map = {
        'Finalizado': 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'Visto': 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'Revisto': 'bg-teal-50 text-teal-800 border-teal-200',
        'Lendo': 'bg-purple-50 text-wine border-purple-200',
        'Relendo': 'bg-indigo-50 text-indigo-800 border-indigo-200',
        'Na Estante': 'bg-amber-50 text-goldtext border-amber-200',
        'Quero Ler': 'bg-cream text-muted border-sand',
        'Quero Ver': 'bg-cream text-muted border-sand'
      };
      return map[status] || 'bg-cream text-ink border-sand';
    }

    function renderRatingStarsDisplay(nota) {
      const val = parseFloat(nota) || 0;
      if (val <= 0) return '<span class="text-[11px] text-muted">Sem nota</span>';
      let html = '<span class="inline-flex items-center gap-0.5 text-goldtext text-xs" title="Nota ' + val + '/5">';
      for (let i = 1; i <= 5; i++) {
        if (val >= i) html += '<i class="fa-solid fa-star"></i>';
        else if (val >= i - 0.5) html += '<i class="fa-solid fa-star-half-stroke"></i>';
        else html += '<i class="fa-regular fa-star text-sand"></i>';
      }
      html += `<span class="ml-1 font-bold text-ink">${val}</span></span>`;
      return html;
    }

    function renderCatalogCards(container, items, isBiblio) {
      const admin = state.isAdmin;
      const cardsHtml = items.map(item => {
        if (isBiblio) {
          const total = parseInt(item.total_paginas) || 0;
          const lidas = parseInt(item.paginas_lidas) || 0;
          const pct = total > 0 ? Math.min(100, Math.round((lidas / total) * 100)) : 0;
          const bookmark = `${lidas}/${total} páginas`;
          const hasFooter = admin || Boolean(item.link);

          return `
            <article class="bg-cardbg rounded-2xl border border-sand hover:border-goldborder p-5 shadow-2xs flex flex-col justify-between gap-4 transition">
              <div class="space-y-3">
                <div class="flex items-start justify-between gap-2">
                  <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${getStatusBadgeClass(item.status)}">${escapeHtml(item.status)}</span>
                    ${item.acervo_pessoal ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50/90 text-goldtext border border-goldborder" title="Faz parte do acervo pessoal"><i class="fa-solid fa-bookmark mr-1"></i>Acervo</span>` : ''}
                  </div>
                  ${renderRatingStarsDisplay(item.nota)}
                </div>

                <div>
                  <h3 class="font-editorial text-lg font-bold text-ink leading-snug">${escapeHtml(item.titulo)}</h3>
                  <p class="text-xs font-semibold text-wine mt-0.5">${escapeHtml(item.autor || 'Autor não informado')}</p>
                  ${item.nacionalidade ? `<p class="text-[11px] text-muted mt-0.5">${escapeHtml(item.nacionalidade)}</p>` : ''}
                </div>

                <div class="flex flex-wrap gap-1.5 text-[11px]">
                  ${item.genero_textual ? `<span class="px-2 py-0.5 rounded-lg bg-paper border border-sand text-ink">${escapeHtml(item.genero_textual)}</span>` : ''}
                  ${item.genero_tematico ? `<span class="px-2 py-0.5 rounded-lg bg-paper border border-sand text-ink">${escapeHtml(item.genero_tematico)}</span>` : ''}
                  ${item.formato ? `<span class="px-2 py-0.5 rounded-lg bg-cream text-muted font-medium">${escapeHtml(item.formato)}</span>` : ''}
                </div>

                <div class="p-3 rounded-xl bg-paper border border-sand/80 space-y-1.5">
                  <div class="flex items-center justify-between text-[11px]">
                    <span class="font-semibold text-muted">Bookmark</span>
                    <span class="font-bold text-ink">${bookmark} (${pct}%)</span>
                  </div>
                  <div class="w-full h-1.5 rounded-full bg-sand overflow-hidden">
                    <div class="h-full bg-wine transition-all" style="width: ${pct}%"></div>
                  </div>
                </div>

                <div class="space-y-1 text-[11px] text-muted">
                  ${(item.data_inicio || item.data_termino) ? `<div><i class="fa-regular fa-calendar mr-1 text-wine"></i>${item.data_inicio ? 'Início: ' + formatDateBR(item.data_inicio) : ''}${item.data_inicio && item.data_termino ? ' • ' : ''}${item.data_termino ? 'Término: ' + formatDateBR(item.data_termino) : ''}</div>` : ''}
                  ${item.desafio ? `<div class="text-goldtext font-semibold"><i class="fa-solid fa-trophy mr-1"></i>${escapeHtml(item.desafio)}</div>` : ''}
                </div>
              </div>

              ${hasFooter ? `
              <div class="pt-3 border-t border-sand/70 flex items-center justify-between gap-2">
                <div class="flex items-center gap-1.5">
                  ${admin ? `
                    <button type="button" onclick="quickIncrementPages('${item.id}', 10)" class="px-2.5 py-1 rounded-lg bg-paper hover:bg-cream text-[11px] font-bold text-wine border border-sand transition cursor-pointer" title="Avançar +10 páginas">+10 pág</button>
                    ${item.status !== 'Finalizado' ? `<button type="button" onclick="quickCompleteBook('${item.id}')" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-[11px] font-bold text-emerald-800 border border-emerald-200 transition cursor-pointer" title="Marcar como Finalizado"><i class="fa-solid fa-check"></i></button>` : ''}
                  ` : ''}
                </div>
                <div class="flex items-center gap-1">
                  ${item.link ? `<a href="${escapeHtml(item.link)}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 px-2.5 h-7 rounded-lg bg-paper hover:bg-cream text-wine border border-sand text-xs font-semibold transition" title="Abrir link"><i class="fa-solid fa-arrow-up-right-from-square"></i>${!admin ? '<span>Resenha / Link</span>' : ''}</a>` : ''}
                  ${admin ? `
                    <button type="button" onclick="editEntry('biblio', '${item.id}')" class="w-7 h-7 rounded-lg bg-paper hover:bg-cream text-ink border border-sand flex items-center justify-center text-xs transition cursor-pointer" title="Editar"><i class="fa-solid fa-pen"></i></button>
                    <button type="button" onclick="requestDeleteEntry('biblio', '${item.id}')" class="w-7 h-7 rounded-lg bg-paper hover:bg-red-50 text-red-700 border border-sand flex items-center justify-center text-xs transition cursor-pointer" title="Excluir"><i class="fa-solid fa-trash"></i></button>
                  ` : ''}
                </div>
              </div>` : ''}
            </article>
          `;
        } else {
          const total = parseInt(item.total_episodios) || 0;
          const vistos = parseInt(item.episodios_vistos) || 0;
          const pct = total > 0 ? Math.min(100, Math.round((vistos / total) * 100)) : 0;
          const assistido = `${vistos}/${total} ep.`;
          const hasFooter = admin || Boolean(item.link);

          return `
            <article class="bg-cardbg rounded-2xl border border-sand hover:border-goldborder p-5 shadow-2xs flex flex-col justify-between gap-4 transition">
              <div class="space-y-3">
                <div class="flex items-start justify-between gap-2">
                  <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${getStatusBadgeClass(item.status)}">${escapeHtml(item.status)}</span>
                    ${item.acervo_pessoal ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50/90 text-goldtext border border-goldborder" title="Faz parte do acervo pessoal"><i class="fa-solid fa-bookmark mr-1"></i>Acervo</span>` : ''}
                  </div>
                  ${renderRatingStarsDisplay(item.nota)}
                </div>

                <div>
                  <div class="flex items-baseline justify-between gap-2">
                    <h3 class="font-editorial text-lg font-bold text-ink leading-snug">${escapeHtml(item.titulo)}</h3>
                    ${item.ano ? `<span class="text-xs font-bold text-muted shrink-0">${escapeHtml(item.ano)}</span>` : ''}
                  </div>
                  <p class="text-xs font-semibold text-wine mt-0.5">${escapeHtml(item.tipo || 'Obra Audiovisual')}${item.temporada ? ` • ${escapeHtml(item.temporada)}` : ''}</p>
                  ${item.direcao ? `<p class="text-[11px] text-muted mt-0.5">Dir.: ${escapeHtml(item.direcao)}</p>` : ''}
                </div>

                <div class="flex flex-wrap gap-1.5 text-[11px]">
                  ${item.genero ? `<span class="px-2 py-0.5 rounded-lg bg-paper border border-sand text-ink">${escapeHtml(item.genero)}</span>` : ''}
                  ${item.formato ? `<span class="px-2 py-0.5 rounded-lg bg-cream text-muted font-medium">${escapeHtml(item.formato)}</span>` : ''}
                  ${item.canal ? `<span class="px-2 py-0.5 rounded-lg bg-purple-50 text-wine font-semibold">${escapeHtml(item.canal)}</span>` : ''}
                </div>

                ${total > 0 ? `
                <div class="p-3 rounded-xl bg-paper border border-sand/80 space-y-1.5">
                  <div class="flex items-center justify-between text-[11px]">
                    <span class="font-semibold text-muted">Total Assistido</span>
                    <span class="font-bold text-ink">${assistido} (${pct}%)</span>
                  </div>
                  <div class="w-full h-1.5 rounded-full bg-sand overflow-hidden">
                    <div class="h-full bg-terracotta transition-all" style="width: ${pct}%"></div>
                  </div>
                </div>` : ''}

                <div class="space-y-1 text-[11px] text-muted">
                  ${item.assistido_em ? `<div><i class="fa-regular fa-calendar-check mr-1 text-wine"></i>Assistido em: ${formatDateBR(item.assistido_em)}</div>` : ''}
                  ${item.desafio ? `<div class="text-goldtext font-semibold"><i class="fa-solid fa-trophy mr-1"></i>${escapeHtml(item.desafio)}</div>` : ''}
                </div>
              </div>

              ${hasFooter ? `
              <div class="pt-3 border-t border-sand/70 flex items-center justify-between gap-2">
                <div class="flex items-center gap-1.5">
                  ${admin ? `
                    ${(total > 0 && vistos < total) ? `<button type="button" onclick="quickIncrementEpisode('${item.id}')" class="px-2.5 py-1 rounded-lg bg-paper hover:bg-cream text-[11px] font-bold text-wine border border-sand transition cursor-pointer" title="Avançar +1 episódio">+1 ep</button>` : ''}
                    ${(item.status !== 'Visto' && item.status !== 'Revisto') ? `<button type="button" onclick="quickCompleteFilmo('${item.id}')" class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-[11px] font-bold text-emerald-800 border border-emerald-200 transition cursor-pointer" title="Marcar como Visto"><i class="fa-solid fa-check"></i></button>` : ''}
                  ` : ''}
                </div>
                <div class="flex items-center gap-1">
                  ${item.link ? `<a href="${escapeHtml(item.link)}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 px-2.5 h-7 rounded-lg bg-paper hover:bg-cream text-wine border border-sand text-xs font-semibold transition" title="Abrir link"><i class="fa-solid fa-arrow-up-right-from-square"></i>${!admin ? '<span>Resenha / Link</span>' : ''}</a>` : ''}
                  ${admin ? `
                    <button type="button" onclick="editEntry('filmo', '${item.id}')" class="w-7 h-7 rounded-lg bg-paper hover:bg-cream text-ink border border-sand flex items-center justify-center text-xs transition cursor-pointer" title="Editar"><i class="fa-solid fa-pen"></i></button>
                    <button type="button" onclick="requestDeleteEntry('filmo', '${item.id}')" class="w-7 h-7 rounded-lg bg-paper hover:bg-red-50 text-red-700 border border-sand flex items-center justify-center text-xs transition cursor-pointer" title="Excluir"><i class="fa-solid fa-trash"></i></button>
                  ` : ''}
                </div>
              </div>` : ''}
            </article>
          `;
        }
      }).join('');

      container.innerHTML = `<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">${cardsHtml}</div>`;
    }

    function renderCatalogTable(container, items, isBiblio) {
      const admin = state.isAdmin;
      if (isBiblio) {
        const rows = items.map(b => {
          const total = parseInt(b.total_paginas) || 0;
          const lidas = parseInt(b.paginas_lidas) || 0;
          return `
            <tr class="border-b border-sand/60 hover:bg-paper/70 text-xs">
              <td class="py-3 px-4 font-bold text-ink">
                <div class="flex items-center gap-1.5">
                  <span>${escapeHtml(b.titulo)}</span>
                  ${b.acervo_pessoal ? `<span class="px-1.5 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-goldtext border border-goldborder" title="Acervo Pessoal"><i class="fa-solid fa-bookmark"></i></span>` : ''}
                </div>
                <div class="text-[11px] font-normal text-muted">${escapeHtml(b.autor || '')}</div>
              </td>
              <td class="py-3 px-3"><span class="px-2 py-0.5 rounded-full text-[11px] font-bold border ${getStatusBadgeClass(b.status)}">${escapeHtml(b.status)}</span></td>
              <td class="py-3 px-3 text-muted">${escapeHtml(b.genero_textual || '')}${b.genero_tematico ? ` / ${escapeHtml(b.genero_tematico)}` : ''}</td>
              <td class="py-3 px-3 font-semibold text-ink">${lidas}/${total} pág.</td>
              <td class="py-3 px-3">${renderRatingStarsDisplay(b.nota)}</td>
              <td class="py-3 px-3 text-muted">${escapeHtml(b.desafio || '-')}</td>
              <td class="py-3 px-4 text-right whitespace-nowrap">
                ${b.link ? `<a href="${escapeHtml(b.link)}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center justify-center px-2 py-1 rounded-lg bg-paper hover:bg-cream text-wine border border-sand mr-1" title="Abrir link"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>` : ''}
                ${admin ? `
                  <button type="button" onclick="editEntry('biblio', '${b.id}')" class="px-2 py-1 rounded-lg bg-paper hover:bg-cream text-ink border border-sand mr-1 cursor-pointer"><i class="fa-solid fa-pen"></i></button>
                  <button type="button" onclick="requestDeleteEntry('biblio', '${b.id}')" class="px-2 py-1 rounded-lg bg-paper hover:bg-red-50 text-red-700 border border-sand cursor-pointer"><i class="fa-solid fa-trash"></i></button>
                ` : ''}
              </td>
            </tr>
          `;
        }).join('');
        container.innerHTML = `
          <div class="bg-cardbg rounded-2xl border border-sand overflow-x-auto shadow-2xs">
            <table class="w-full text-left border-collapse">
              <thead>
                <tr class="bg-paper border-b border-sand text-[11px] uppercase tracking-wider text-muted">
                  <th class="py-3 px-4">Título / Autor</th>
                  <th class="py-3 px-3">Status</th>
                  <th class="py-3 px-3">Gêneros</th>
                  <th class="py-3 px-3">Bookmark</th>
                  <th class="py-3 px-3">Nota</th>
                  <th class="py-3 px-3">Desafio</th>
                  <th class="py-3 px-4 text-right">${admin ? 'Ações' : 'Link'}</th>
                </tr>
              </thead>
              <tbody>${rows}</tbody>
            </table>
          </div>
        `;
      } else {
        const rows = items.map(f => {
          const total = parseInt(f.total_episodios) || 0;
          const vistos = parseInt(f.episodios_vistos) || 0;
          return `
            <tr class="border-b border-sand/60 hover:bg-paper/70 text-xs">
              <td class="py-3 px-4 font-bold text-ink">
                <div class="flex items-center gap-1.5">
                  <span>${escapeHtml(f.titulo)} ${f.ano ? `<span class="text-muted font-normal">(${escapeHtml(f.ano)})</span>` : ''}</span>
                  ${f.acervo_pessoal ? `<span class="px-1.5 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-goldtext border border-goldborder" title="Acervo Pessoal"><i class="fa-solid fa-bookmark"></i></span>` : ''}
                </div>
                <div class="text-[11px] font-normal text-muted">${escapeHtml(f.tipo || '')} ${f.direcao ? `• Dir.: ${escapeHtml(f.direcao)}` : ''}</div>
              </td>
              <td class="py-3 px-3"><span class="px-2 py-0.5 rounded-full text-[11px] font-bold border ${getStatusBadgeClass(f.status)}">${escapeHtml(f.status)}</span></td>
              <td class="py-3 px-3 text-muted">${escapeHtml(f.canal || f.formato || '-')}</td>
              <td class="py-3 px-3 font-semibold text-ink">${total > 0 ? `${vistos}/${total} ep.` : '—'}</td>
              <td class="py-3 px-3">${renderRatingStarsDisplay(f.nota)}</td>
              <td class="py-3 px-3 text-muted">${f.assistido_em ? formatDateBR(f.assistido_em) : '-'}</td>
              <td class="py-3 px-4 text-right whitespace-nowrap">
                ${f.link ? `<a href="${escapeHtml(f.link)}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center justify-center px-2 py-1 rounded-lg bg-paper hover:bg-cream text-wine border border-sand mr-1" title="Abrir link"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>` : ''}
                ${admin ? `
                  <button type="button" onclick="editEntry('filmo', '${f.id}')" class="px-2 py-1 rounded-lg bg-paper hover:bg-cream text-ink border border-sand mr-1 cursor-pointer"><i class="fa-solid fa-pen"></i></button>
                  <button type="button" onclick="requestDeleteEntry('filmo', '${f.id}')" class="px-2 py-1 rounded-lg bg-paper hover:bg-red-50 text-red-700 border border-sand cursor-pointer"><i class="fa-solid fa-trash"></i></button>
                ` : ''}
              </td>
            </tr>
          `;
        }).join('');
        container.innerHTML = `
          <div class="bg-cardbg rounded-2xl border border-sand overflow-x-auto shadow-2xs">
            <table class="w-full text-left border-collapse">
              <thead>
                <tr class="bg-paper border-b border-sand text-[11px] uppercase tracking-wider text-muted">
                  <th class="py-3 px-4">Título / Tipo</th>
                  <th class="py-3 px-3">Status</th>
                  <th class="py-3 px-3">Canal / Formato</th>
                  <th class="py-3 px-3">Assistido</th>
                  <th class="py-3 px-3">Nota</th>
                  <th class="py-3 px-3">Data</th>
                  <th class="py-3 px-4 text-right">${admin ? 'Ações' : 'Link'}</th>
                </tr>
              </thead>
              <tbody>${rows}</tbody>
            </table>
          </div>
        `;
      }
    }

    // =========================================================================
    // AÇÕES RÁPIDAS NOS CARDS (PERSISTIDAS NO MYSQL)
    // =========================================================================
    async function quickIncrementPages(id, delta) {
      if (!state.isAdmin) return;
      const book = state.bibliodeka.find(b => String(b.id) === String(id));
      if (!book) return;
      const copy = { ...book };
      const total = parseInt(copy.total_paginas) || 0;
      let next = (parseInt(copy.paginas_lidas) || 0) + delta;
      if (total > 0 && next >= total) {
        next = total;
        copy.status = 'Finalizado';
        if (!copy.data_termino) copy.data_termino = todayISO();
      } else if (copy.status === 'Quero Ler' || copy.status === 'Na Estante') {
        copy.status = 'Lendo';
        if (!copy.data_inicio) copy.data_inicio = todayISO();
      }
      copy.paginas_lidas = next;

      try {
        const res = await apiRequest('save_biblio', copy);
        const idx = state.bibliodeka.findIndex(b => String(b.id) === String(id));
        if (idx >= 0) state.bibliodeka[idx] = res.item;
        renderCatalog();
        showToast(`Progresso salvo: ${next}${total ? '/' + total : ''} páginas.`, 'success');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    async function quickCompleteBook(id) {
      if (!state.isAdmin) return;
      const book = state.bibliodeka.find(b => String(b.id) === String(id));
      if (!book) return;
      const copy = { ...book, status: 'Finalizado' };
      if ((parseInt(copy.total_paginas) || 0) > 0) copy.paginas_lidas = parseInt(copy.total_paginas);
      if (!copy.data_termino) copy.data_termino = todayISO();

      try {
        const res = await apiRequest('save_biblio', copy);
        const idx = state.bibliodeka.findIndex(b => String(b.id) === String(id));
        if (idx >= 0) state.bibliodeka[idx] = res.item;
        renderCatalog();
        showToast(`"${copy.titulo}" marcado como Finalizado!`, 'success');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    async function quickIncrementEpisode(id) {
      if (!state.isAdmin) return;
      const item = state.filmodeka.find(f => String(f.id) === String(id));
      if (!item) return;
      const total = parseInt(item.total_episodios) || 0;
      if (total <= 0) return;
      const copy = { ...item };
      let next = (parseInt(copy.episodios_vistos) || 0) + 1;
      if (next >= total) {
        next = total;
        copy.status = 'Visto';
        if (!copy.assistido_em) copy.assistido_em = todayISO();
      }
      copy.episodios_vistos = next;

      try {
        const res = await apiRequest('save_filmo', copy);
        const idx = state.filmodeka.findIndex(f => String(f.id) === String(id));
        if (idx >= 0) state.filmodeka[idx] = res.item;
        renderCatalog();
        showToast(`Episódio salvo: ${next}/${total}.`, 'success');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    async function quickCompleteFilmo(id) {
      if (!state.isAdmin) return;
      const item = state.filmodeka.find(f => String(f.id) === String(id));
      if (!item) return;
      const copy = { ...item, status: 'Visto' };
      const total = parseInt(copy.total_episodios) || 0;
      if (total > 0) copy.episodios_vistos = total;
      if (!copy.assistido_em) copy.assistido_em = todayISO();

      try {
        const res = await apiRequest('save_filmo', copy);
        const idx = state.filmodeka.findIndex(f => String(f.id) === String(id));
        if (idx >= 0) state.filmodeka[idx] = res.item;
        renderCatalog();
        showToast(`"${copy.titulo}" marcado como Visto!`, 'success');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    // =========================================================================
    // MODAL DE CADASTRO / EDIÇÃO & WIDGET DE ESTRELAS
    // =========================================================================
    function renderStarWidgets() {
      ['b', 'f'].forEach(prefix => {
        const container = document.getElementById(`${prefix}_stars_widget`);
        if (!container) return;
        let html = '';
        for (let i = 1; i <= 5; i++) {
          html += `<button type="button" data-star="${i}" onclick="setRatingValue('${prefix}', ${i})" class="text-sand hover:text-goldtext transition cursor-pointer"><i class="fa-solid fa-star"></i></button>`;
        }
        container.innerHTML = html;
      });
    }

    function setRatingValue(prefix, val) {
      const clamped = Math.max(0, Math.min(5, parseFloat(val) || 0));
      const input = document.getElementById(`${prefix}_nota`);
      if (input) input.value = clamped;
      updateStarsVisual(prefix, clamped);
    }

    function syncRatingFromInput(prefix) {
      const input = document.getElementById(`${prefix}_nota`);
      const val = Math.max(0, Math.min(5, parseFloat(input?.value) || 0));
      updateStarsVisual(prefix, val);
    }

    function updateStarsVisual(prefix, val) {
      const container = document.getElementById(`${prefix}_stars_widget`);
      if (!container) return;
      container.querySelectorAll('button[data-star]').forEach(btn => {
        const idx = parseInt(btn.getAttribute('data-star'));
        const icon = btn.querySelector('i');
        if (val >= idx) {
          btn.className = 'text-goldtext transition cursor-pointer';
          icon.className = 'fa-solid fa-star';
        } else if (val >= idx - 0.5) {
          btn.className = 'text-goldtext transition cursor-pointer';
          icon.className = 'fa-solid fa-star-half-stroke';
        } else {
          btn.className = 'text-sand hover:text-goldtext transition cursor-pointer';
          icon.className = 'fa-regular fa-star';
        }
      });
    }

    function openEntryModal(category = 'biblio', item = null) {
      if (!state.isAdmin) {
        openLoginModal();
        return;
      }
      document.getElementById('entryForm').reset();
      document.getElementById('entryId').value = item ? item.id : '';
      document.getElementById('modalTitle').textContent = item ? 'Editar Registro Cultural' : 'Novo Cadastro Cultural';
      document.getElementById('modalTypeSwitcher').classList.toggle('hidden', Boolean(item));

      setModalCategory(category);

      if (category === 'biblio') {
        document.getElementById('b_titulo').value = item?.titulo || '';
        document.getElementById('b_status').value = item?.status || 'Quero Ler';
        document.getElementById('b_autor').value = item?.autor || '';
        document.getElementById('b_nacionalidade').value = item?.nacionalidade || '';
        document.getElementById('b_genero_textual').value = item?.genero_textual || 'Romance';
        document.getElementById('b_genero_tematico').value = item?.genero_tematico || 'Drama';
        document.getElementById('b_formato').value = item?.formato || 'paperback';
        document.getElementById('b_data_inicio').value = item?.data_inicio || '';
        document.getElementById('b_data_termino').value = item?.data_termino || '';
        setRatingValue('b', item?.nota || 0);
        document.getElementById('b_total_paginas').value = item?.total_paginas ?? 0;
        document.getElementById('b_paginas_lidas').value = item?.paginas_lidas ?? 0;
        document.getElementById('b_desafio').value = item?.desafio || '';
        document.getElementById('b_link').value = item?.link || '';
        document.getElementById('b_acervo_pessoal').checked = Boolean(item?.acervo_pessoal);
        updateBookmarkPreview();
      } else {
        document.getElementById('f_titulo').value = item?.titulo || '';
        document.getElementById('f_tipo').value = item?.tipo || 'Longa Metragem';
        document.getElementById('f_ano').value = item?.ano || '';
        document.getElementById('f_status').value = item?.status || 'Quero Ver';
        document.getElementById('f_assistido_em').value = item?.assistido_em || '';
        setRatingValue('f', item?.nota || 0);
        document.getElementById('f_genero').value = item?.genero || 'Drama';
        document.getElementById('f_formato').value = item?.formato || 'Streaming';
        document.getElementById('f_canal').value = item?.canal || '';
        document.getElementById('f_direcao').value = item?.direcao || '';
        document.getElementById('f_roteiro').value = item?.roteiro || '';
        document.getElementById('f_temporada').value = item?.temporada || '';
        document.getElementById('f_total_episodios').value = item?.total_episodios ?? 0;
        document.getElementById('f_episodios_vistos').value = item?.episodios_vistos ?? 0;
        document.getElementById('f_desafio').value = item?.desafio || '';
        document.getElementById('f_link').value = item?.link || '';
        document.getElementById('f_acervo_pessoal').checked = Boolean(item?.acervo_pessoal);
        updateWatchedPreview();
      }

      document.getElementById('entryModal').classList.remove('hidden');
    }

    function closeEntryModal() {
      document.getElementById('entryModal').classList.add('hidden');
    }

    function setModalCategory(category) {
      document.getElementById('entryCategory').value = category;
      const isBiblio = category === 'biblio';
      document.getElementById('fieldsBiblio').classList.toggle('hidden', !isBiblio);
      document.getElementById('fieldsFilmo').classList.toggle('hidden', isBiblio);

      document.getElementById('switchTypeBiblio').className = isBiblio
        ? 'px-4 py-2 rounded-t-xl text-xs font-bold border-b-2 border-wine text-wine bg-white transition cursor-pointer'
        : 'px-4 py-2 rounded-t-xl text-xs font-medium border-b-2 border-transparent text-muted hover:text-ink transition cursor-pointer';
      document.getElementById('switchTypeFilmo').className = !isBiblio
        ? 'px-4 py-2 rounded-t-xl text-xs font-bold border-b-2 border-wine text-wine bg-white transition cursor-pointer'
        : 'px-4 py-2 rounded-t-xl text-xs font-medium border-b-2 border-transparent text-muted hover:text-ink transition cursor-pointer';
    }

    function updateBookmarkPreview() {
      const total = Math.max(0, parseInt(document.getElementById('b_total_paginas')?.value) || 0);
      const lidas = Math.max(0, parseInt(document.getElementById('b_paginas_lidas')?.value) || 0);
      const pct = total > 0 ? Math.min(100, Math.round((lidas / total) * 100)) : 0;
      const txt = document.getElementById('b_bookmark_text');
      const bar = document.getElementById('b_bookmark_bar');
      if (txt) txt.textContent = `${lidas}/${total} páginas (${pct}%)`;
      if (bar) bar.style.width = `${pct}%`;
    }

    function updateWatchedPreview() {
      const total = Math.max(0, parseInt(document.getElementById('f_total_episodios')?.value) || 0);
      const vistos = Math.max(0, parseInt(document.getElementById('f_episodios_vistos')?.value) || 0);
      const pct = total > 0 ? Math.min(100, Math.round((vistos / total) * 100)) : 0;
      const txt = document.getElementById('f_watched_text');
      const bar = document.getElementById('f_watched_bar');
      if (txt) txt.textContent = total > 0 ? `${vistos}/${total} episódios (${pct}%)` : 'Oculto no card (0 episódios)';
      if (bar) bar.style.width = `${pct}%`;
    }

    function onFilmoTypeChange() {
      const tipo = document.getElementById('f_tipo').value;
      const totalInput = document.getElementById('f_total_episodios');
      if (['Longa Metragem', 'Longa Metragem de Animação', 'Documentário', 'Curta-Metragem', 'Especial'].includes(tipo)) {
        totalInput.value = 0;
      }
      updateWatchedPreview();
    }

    async function saveEntry(event) {
      event.preventDefault();
      if (!state.isAdmin) return;
      const category = document.getElementById('entryCategory').value;
      const existingId = document.getElementById('entryId').value;

      if (category === 'biblio') {
        const titulo = document.getElementById('b_titulo').value.trim();
        if (!titulo) {
          showToast('Informe o título do livro ou publicação.', 'error');
          return;
        }
        const payload = {
          id: existingId || null,
          titulo,
          status: document.getElementById('b_status').value,
          autor: document.getElementById('b_autor').value.trim(),
          nacionalidade: document.getElementById('b_nacionalidade').value.trim(),
          genero_textual: document.getElementById('b_genero_textual').value.trim(),
          genero_tematico: document.getElementById('b_genero_tematico').value.trim(),
          formato: document.getElementById('b_formato').value,
          data_inicio: document.getElementById('b_data_inicio').value,
          data_termino: document.getElementById('b_data_termino').value,
          nota: parseFloat(document.getElementById('b_nota').value) || 0,
          total_paginas: Math.max(0, parseInt(document.getElementById('b_total_paginas').value) || 0),
          paginas_lidas: Math.max(0, parseInt(document.getElementById('b_paginas_lidas').value) || 0),
          desafio: document.getElementById('b_desafio').value.trim(),
          link: document.getElementById('b_link').value.trim(),
          acervo_pessoal: document.getElementById('b_acervo_pessoal').checked
        };

        try {
          const res = await apiRequest('save_biblio', payload);
          if (existingId) {
            const idx = state.bibliodeka.findIndex(b => String(b.id) === String(existingId));
            if (idx >= 0) state.bibliodeka[idx] = res.item;
          } else {
            state.bibliodeka.unshift(res.item);
          }
          closeEntryModal();
          updateTabBadges();
          refreshChallengeSuggestions();
          switchTab('biblio');
          showToast(existingId ? 'Livro atualizado no MySQL!' : 'Livro cadastrado no BiblioDeka!', 'success');
        } catch (err) {
          showToast(err.message, 'error');
        }
      } else {
        const titulo = document.getElementById('f_titulo').value.trim();
        if (!titulo) {
          showToast('Informe o título do filme, série ou novela.', 'error');
          return;
        }
        const payload = {
          id: existingId || null,
          titulo,
          tipo: document.getElementById('f_tipo').value,
          ano: document.getElementById('f_ano').value ? parseInt(document.getElementById('f_ano').value) : '',
          status: document.getElementById('f_status').value,
          assistido_em: document.getElementById('f_assistido_em').value,
          nota: parseFloat(document.getElementById('f_nota').value) || 0,
          genero: document.getElementById('f_genero').value.trim(),
          formato: document.getElementById('f_formato').value,
          canal: document.getElementById('f_canal').value.trim(),
          direcao: document.getElementById('f_direcao').value.trim(),
          roteiro: document.getElementById('f_roteiro').value.trim(),
          temporada: document.getElementById('f_temporada').value.trim(),
          total_episodios: Math.max(0, parseInt(document.getElementById('f_total_episodios').value) || 0),
          episodios_vistos: Math.max(0, parseInt(document.getElementById('f_episodios_vistos').value) || 0),
          desafio: document.getElementById('f_desafio').value.trim(),
          link: document.getElementById('f_link').value.trim(),
          acervo_pessoal: document.getElementById('f_acervo_pessoal').checked
        };

        try {
          const res = await apiRequest('save_filmo', payload);
          if (existingId) {
            const idx = state.filmodeka.findIndex(f => String(f.id) === String(existingId));
            if (idx >= 0) state.filmodeka[idx] = res.item;
          } else {
            state.filmodeka.unshift(res.item);
          }
          closeEntryModal();
          updateTabBadges();
          refreshChallengeSuggestions();
          switchTab('filmo');
          showToast(existingId ? 'Obra atualizada no MySQL!' : 'Obra cadastrada no FilmoDeka!', 'success');
        } catch (err) {
          showToast(err.message, 'error');
        }
      }
    }

    function editEntry(category, id) {
      if (!state.isAdmin) return;
      const list = category === 'biblio' ? state.bibliodeka : state.filmodeka;
      const item = list.find(i => String(i.id) === String(id));
      if (item) openEntryModal(category, item);
    }

    function requestDeleteEntry(category, id) {
      if (!state.isAdmin) return;
      const list = category === 'biblio' ? state.bibliodeka : state.filmodeka;
      const item = list.find(i => String(i.id) === String(id));
      if (!item) return;
      document.getElementById('confirmMessage').textContent = `Deseja remover "${item.titulo}" permanentemente do banco MySQL?`;
      const btn = document.getElementById('confirmDeleteBtn');
      btn.onclick = async () => {
        try {
          await apiRequest('delete', { category, id });
          if (category === 'biblio') {
            state.bibliodeka = state.bibliodeka.filter(b => String(b.id) !== String(id));
          } else {
            state.filmodeka = state.filmodeka.filter(f => String(f.id) !== String(id));
          }
          closeConfirmModal();
          refreshActiveView();
          showToast('Registro excluído.', 'info');
        } catch (err) {
          showToast(err.message, 'error');
        }
      };
      document.getElementById('confirmModal').classList.remove('hidden');
    }

    function closeConfirmModal() {
      document.getElementById('confirmModal').classList.add('hidden');
    }

    // =========================================================================
    // DASHBOARD & ESTATÍSTICAS
    // =========================================================================
    function setStatsPreset(preset) {
      state.statsPreset = preset;
      document.querySelectorAll('.preset-btn').forEach(btn => {
        const isCurrent = btn.getAttribute('data-preset') === preset;
        btn.className = isCurrent
          ? 'preset-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-wine text-white border border-wine transition cursor-pointer'
          : 'preset-btn px-3 py-1.5 rounded-xl text-xs font-semibold bg-paper hover:bg-cream text-ink border border-sand transition cursor-pointer';
      });

      const startEl = document.getElementById('statsDateStart');
      const endEl = document.getElementById('statsDateEnd');
      const now = new Date();
      const endStr = todayISO();

      if (preset === 'all') {
        startEl.value = '';
        endEl.value = '';
      } else if (preset === 'this_month') {
        startEl.value = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
        endEl.value = endStr;
      } else if (preset === 'last_30') {
        const d = new Date(now);
        d.setDate(d.getDate() - 30);
        startEl.value = d.toISOString().slice(0, 10);
        endEl.value = endStr;
      } else if (preset === 'last_90') {
        const d = new Date(now);
        d.setDate(d.getDate() - 90);
        startEl.value = d.toISOString().slice(0, 10);
        endEl.value = endStr;
      } else if (preset === 'this_year') {
        startEl.value = `${now.getFullYear()}-01-01`;
        endEl.value = endStr;
      }
      renderDashboard();
    }

    function onCustomStatsDateChange() {
      state.statsPreset = 'custom';
      document.querySelectorAll('.preset-btn').forEach(btn => {
        btn.className = 'preset-btn px-3 py-1.5 rounded-xl text-xs font-semibold bg-paper hover:bg-cream text-ink border border-sand transition cursor-pointer';
      });
      renderDashboard();
    }

    function populateStatsChallengeFilter() {
      const sel = document.getElementById('statsChallengeFilter');
      if (!sel) return;
      const current = sel.value;
      const challenges = new Set();
      [...state.bibliodeka, ...state.filmodeka].forEach(i => {
        if (i.desafio && i.desafio.trim()) challenges.add(i.desafio.trim());
      });
      sel.innerHTML = `<option value="">Todos os Desafios</option>` + Array.from(challenges).sort().map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
      if (challenges.has(current)) sel.value = current;
    }

    function isDateInRange(dateStr, start, end) {
      if (!start && !end) return true;
      if (!dateStr) return false;
      if (start && dateStr < start) return false;
      if (end && dateStr > end) return false;
      return true;
    }

    function renderDashboard() {
      const start = document.getElementById('statsDateStart')?.value || '';
      const end = document.getElementById('statsDateEnd')?.value || '';
      const challenge = document.getElementById('statsChallengeFilter')?.value || '';

      const books = state.bibliodeka.filter(b => {
        if (challenge && b.desafio !== challenge) return false;
        const refDate = b.data_termino || b.data_inicio || '';
        return isDateInRange(refDate, start, end);
      });

      const movies = state.filmodeka.filter(f => {
        if (challenge && f.desafio !== challenge) return false;
        return isDateInRange(f.assistido_em || '', start, end);
      });

      const finishedBooks = books.filter(b => b.status === 'Finalizado').length;
      const totalPagesRead = books.reduce((acc, b) => acc + (parseInt(b.paginas_lidas) || 0), 0);
      const watchedMovies = movies.filter(f => f.status === 'Visto' || f.status === 'Revisto').length;
      const totalEpisodesWatched = movies.reduce((acc, f) => acc + (parseInt(f.episodios_vistos) || 0), 0);

      const ratedItems = [...books, ...movies].filter(i => (parseFloat(i.nota) || 0) > 0);
      const avgRating = ratedItems.length
        ? (ratedItems.reduce((acc, i) => acc + (parseFloat(i.nota) || 0), 0) / ratedItems.length).toFixed(1)
        : '—';
      const personalCollectionCount = [...books, ...movies].filter(i => Boolean(i.acervo_pessoal)).length;

      const kpis = [
        { label: 'Livros no Período', value: books.length, sub: `${finishedBooks} finalizado(s)`, icon: 'fa-book', color: 'text-wine' },
        { label: 'Páginas Lidas', value: totalPagesRead.toLocaleString('pt-BR'), sub: 'Somatório acumulado', icon: 'fa-file-lines', color: 'text-goldtext' },
        { label: 'Obras Audiovisuais', value: movies.length, sub: `${watchedMovies} vista(s) / revista(s)`, icon: 'fa-film', color: 'text-wine' },
        { label: 'Episódios / Filmes Vistos', value: totalEpisodesWatched.toLocaleString('pt-BR'), sub: 'Unidades assistidas', icon: 'fa-tv', color: 'text-terracotta' },
        { label: 'Média Geral de Notas', value: avgRating, sub: `${ratedItems.length} obra(s) avaliada(s)`, icon: 'fa-star', color: 'text-goldtext' },
        { label: 'Acervo Pessoal', value: personalCollectionCount, sub: `De ${books.length + movies.length} item(ns) no filtro`, icon: 'fa-bookmark', color: 'text-goldtext' }
      ];

      document.getElementById('statsKpiGrid').innerHTML = kpis.map(k => `
        <div class="bg-cardbg p-5 rounded-2xl border border-sand shadow-2xs flex items-center justify-between gap-4">
          <div>
            <div class="text-[11px] font-bold uppercase tracking-wider text-muted">${k.label}</div>
            <div class="font-editorial text-2xl sm:text-3xl font-bold text-ink mt-1">${k.value}</div>
            <div class="text-xs text-muted mt-0.5">${k.sub}</div>
          </div>
          <div class="w-11 h-11 rounded-2xl bg-paper border border-sand flex items-center justify-center ${k.color} text-lg shrink-0">
            <i class="fa-solid ${k.icon}"></i>
          </div>
        </div>
      `).join('');

      renderMonthlyChart(books, movies);
      renderGenreStats(books, movies);
      renderChallengeStats(books, movies);
    }

    function renderMonthlyChart(books, movies) {
      const container = document.getElementById('monthlyChartContainer');
      const monthMap = {};

      books.forEach(b => {
        const d = b.data_termino || b.data_inicio;
        if (d && d.length >= 7) {
          const ym = d.slice(0, 7);
          if (!monthMap[ym]) monthMap[ym] = { books: 0, movies: 0 };
          monthMap[ym].books += 1;
        }
      });

      movies.forEach(f => {
        const d = f.assistido_em;
        if (d && d.length >= 7) {
          const ym = d.slice(0, 7);
          if (!monthMap[ym]) monthMap[ym] = { books: 0, movies: 0 };
          monthMap[ym].movies += 1;
        }
      });

      const keys = Object.keys(monthMap).sort().slice(-12);
      if (!keys.length) {
        container.innerHTML = `<p class="text-xs text-muted py-6 text-center">Nenhum registro com data preenchida no período selecionado.</p>`;
        return;
      }

      const maxVal = Math.max(1, ...keys.map(k => Math.max(monthMap[k].books, monthMap[k].movies)));

      const bars = keys.map(ym => {
        const [y, m] = ym.split('-');
        const label = `${m}/${y.slice(2)}`;
        const bCount = monthMap[ym].books;
        const mCount = monthMap[ym].movies;
        const bPct = Math.round((bCount / maxVal) * 100);
        const mPct = Math.round((mCount / maxVal) * 100);

        return `
          <div class="flex flex-col items-center gap-2 flex-1 min-w-[44px]">
            <div class="w-full h-36 bg-paper rounded-xl border border-sand/60 p-2 flex items-end justify-center gap-1.5">
              <div class="w-3.5 bg-wine rounded-t-md transition-all" style="height: ${Math.max(bCount > 0 ? 8 : 0, bPct)}%" title="BiblioDeka: ${bCount}"></div>
              <div class="w-3.5 bg-lavender rounded-t-md transition-all" style="height: ${Math.max(mCount > 0 ? 8 : 0, mPct)}%" title="FilmoDeka: ${mCount}"></div>
            </div>
            <div class="text-[11px] font-bold text-ink">${label}</div>
            <div class="text-[10px] text-muted">${bCount}L • ${mCount}A</div>
          </div>
        `;
      }).join('');

      container.innerHTML = `<div class="flex items-end gap-2.5 overflow-x-auto pt-2">${bars}</div>`;
    }

    function renderGenreStats(books, movies) {
      const container = document.getElementById('genreStatsContainer');
      const counts = {};
      books.forEach(b => {
        if (b.genero_tematico) counts[b.genero_tematico] = (counts[b.genero_tematico] || 0) + 1;
      });
      movies.forEach(f => {
        if (f.genero) counts[f.genero] = (counts[f.genero] || 0) + 1;
      });

      const entries = Object.entries(counts).sort((a, b) => b[1] - a[1]).slice(0, 6);
      if (!entries.length) {
        container.innerHTML = `<p class="text-xs text-muted">Sem gêneros registrados para o filtro atual.</p>`;
        return;
      }
      const max = entries[0][1];
      container.innerHTML = entries.map(([genre, count]) => {
        const pct = Math.round((count / max) * 100);
        return `
          <div class="space-y-1">
            <div class="flex justify-between text-xs">
              <span class="font-semibold text-ink">${escapeHtml(genre)}</span>
              <span class="text-muted font-bold">${count}</span>
            </div>
            <div class="w-full h-2 rounded-full bg-paper overflow-hidden border border-sand/60">
              <div class="h-full bg-wine rounded-full" style="width: ${pct}%"></div>
            </div>
          </div>
        `;
      }).join('');
    }

    function renderChallengeStats(books, movies) {
      const container = document.getElementById('challengeStatsContainer');
      const map = {};

      books.forEach(b => {
        if (!b.desafio) return;
        if (!map[b.desafio]) map[b.desafio] = { total: 0, done: 0 };
        map[b.desafio].total += 1;
        if (b.status === 'Finalizado') map[b.desafio].done += 1;
      });

      movies.forEach(f => {
        if (!f.desafio) return;
        if (!map[f.desafio]) map[f.desafio] = { total: 0, done: 0 };
        map[f.desafio].total += 1;
        if (f.status === 'Visto' || f.status === 'Revisto') map[f.desafio].done += 1;
      });

      const entries = Object.entries(map);
      if (!entries.length) {
        container.innerHTML = `<p class="text-xs text-muted">Nenhum desafio encontrado para o período e filtros selecionados.</p>`;
        return;
      }

      container.innerHTML = entries.map(([name, info]) => {
        const pct = Math.round((info.done / info.total) * 100);
        return `
          <div class="p-3 rounded-xl bg-paper border border-sand/80 space-y-1.5">
            <div class="flex justify-between items-center text-xs">
              <span class="font-bold text-ink">${escapeHtml(name)}</span>
              <span class="font-bold text-goldtext">${info.done}/${info.total} (${pct}%)</span>
            </div>
            <div class="w-full h-2 rounded-full bg-sand overflow-hidden">
              <div class="h-full bg-goldtext rounded-full transition-all" style="width: ${pct}%"></div>
            </div>
          </div>
        `;
      }).join('');
    }

    // =========================================================================
    // EXPORTAÇÃO (JSON / CSV)
    // =========================================================================
    function openExportModal() {
      const defaultRadio = document.querySelector('input[name="exportFormatRadio"][value="json"]');
      if (defaultRadio) defaultRadio.checked = true;
      const targetSel = document.getElementById('exportCsvTarget');
      if (targetSel && (state.activeTab === 'biblio' || state.activeTab === 'filmo')) {
        targetSel.value = state.activeTab;
      }
      toggleExportScopeVisibility();
      document.getElementById('exportModal').classList.remove('hidden');
    }

    function closeExportModal() {
      document.getElementById('exportModal').classList.add('hidden');
    }

    function toggleExportScopeVisibility() {
      const selected = document.querySelector('input[name="exportFormatRadio"]:checked')?.value || 'json';
      const box = document.getElementById('exportCsvScopeBox');
      if (box) box.classList.toggle('hidden', selected !== 'csv');
    }

    function executeUnifiedExport() {
      const selected = document.querySelector('input[name="exportFormatRadio"]:checked')?.value || 'json';
      closeExportModal();
      if (selected === 'json') {
        const payload = {
          app: 'Deka Cultural',
          version: 3,
          exportedAt: new Date().toISOString(),
          bibliodeka: state.bibliodeka,
          filmodeka: state.filmodeka
        };
        triggerDownload(JSON.stringify(payload, null, 2), `acervo_deka_${todayISO()}.json`, 'application/json');
        showToast('Backup JSON baixado com sucesso!', 'success');
      } else {
        const target = document.getElementById('exportCsvTarget')?.value || 'biblio';
        exportCSVByCategory(target);
      }
    }

    function exportCSVByCategory(category) {
      const isBiblio = category === 'biblio';
      const list = isBiblio ? state.bibliodeka : state.filmodeka;
      if (!list.length) {
        showToast('Não há registros nesta lista para exportar em CSV.', 'info');
        return;
      }

      if (isBiblio) {
        const headers = [
          'Título', 'Status', 'Data de Início', 'Data de Término',
          'Gênero Textual', 'Gênero Temático', 'Autor', 'Nacionalidade',
          'Nota', 'Formato', 'Total de Páginas', 'Páginas Lidas',
          'Bookmark', 'Desafio', 'Link', 'Acervo Pessoal'
        ];
        const rows = [
          headers.join(';'),
          ...list.map(b => {
            const total = parseInt(b.total_paginas) || 0;
            const lidas = parseInt(b.paginas_lidas) || 0;
            const bookmark = `${lidas}/${total} páginas`;
            const vals = [
              b.titulo, b.status, b.data_inicio, b.data_termino,
              b.genero_textual, b.genero_tematico, b.autor, b.nacionalidade,
              b.nota || '', b.formato, total, lidas,
              bookmark, b.desafio, b.link, b.acervo_pessoal ? 'Sim' : 'Não'
            ];
            return vals.map(v => `"${String(v ?? '').replace(/"/g, '""')}"`).join(';');
          })
        ];
        triggerDownload('\uFEFF' + rows.join('\n'), `bibliodeka_${todayISO()}.csv`, 'text/csv;charset=utf-8;');
      } else {
        const headers = [
          'Título', 'Tipo', 'Ano de Estreia', 'Status', 'Assistido em',
          'Gênero Principal', 'Nota', 'Direção', 'Roteiro', 'Formato',
          'Canal', 'Desafio', 'Total de Episódios', 'Episódios Vistos',
          'Total Assistido', 'Temporada', 'Link', 'Acervo Pessoal'
        ];
        const rows = [
          headers.join(';'),
          ...list.map(f => {
            const total = parseInt(f.total_episodios) || 0;
            const vistos = parseInt(f.episodios_vistos) || 0;
            const assistido = total > 0 ? `${vistos}/${total} episódios` : '';
            const vals = [
              f.titulo, f.tipo, f.ano, f.status, f.assistido_em,
              f.genero, f.nota || '', f.direcao, f.roteiro, f.formato,
              f.canal, f.desafio, total, vistos,
              assistido, f.temporada, f.link, f.acervo_pessoal ? 'Sim' : 'Não'
            ];
            return vals.map(v => `"${String(v ?? '').replace(/"/g, '""')}"`).join(';');
          })
        ];
        triggerDownload('\uFEFF' + rows.join('\n'), `filmodeka_${todayISO()}.csv`, 'text/csv;charset=utf-8;');
      }
      showToast('Planilha CSV exportada com sucesso!', 'success');
    }

    // =========================================================================
    // IMPORTAÇÃO EM LOTE PARA O MYSQL (CSV / JSON - SOMENTE ADMIN)
    // =========================================================================
    let pendingCsvText = '';

    function openUnifiedImportModal(defaultTab = 'csv') {
      if (!state.isAdmin) {
        openLoginModal();
        return;
      }
      pendingCsvText = '';
      const csvInput = document.getElementById('csvFileInput');
      if (csvInput) csvInput.value = '';
      const jsonInput = document.getElementById('jsonImportInput');
      if (jsonInput) jsonInput.value = '';
      const preview = document.getElementById('csvPreviewBox');
      if (preview) {
        preview.classList.add('hidden');
        preview.innerHTML = '';
      }
      document.getElementById('csvTargetCategory').value = 'auto';
      document.getElementById('csvImportMode').value = 'merge';
      switchImportTab(defaultTab);
      document.getElementById('unifiedImportModal').classList.remove('hidden');
    }

    function closeUnifiedImportModal() {
      document.getElementById('unifiedImportModal').classList.add('hidden');
    }

    function switchImportTab(tab) {
      const isCsv = tab === 'csv';
      document.getElementById('importPanelCsv').classList.toggle('hidden', !isCsv);
      document.getElementById('importPanelJson').classList.toggle('hidden', isCsv);

      document.getElementById('impTabCsv').className = isCsv
        ? 'px-4 py-2 rounded-t-xl text-xs font-bold border-b-2 border-wine text-wine bg-cardbg transition cursor-pointer'
        : 'px-4 py-2 rounded-t-xl text-xs font-medium border-b-2 border-transparent text-muted hover:text-ink transition cursor-pointer';
      document.getElementById('impTabJson').className = !isCsv
        ? 'px-4 py-2 rounded-t-xl text-xs font-bold border-b-2 border-wine text-wine bg-cardbg transition cursor-pointer'
        : 'px-4 py-2 rounded-t-xl text-xs font-medium border-b-2 border-transparent text-muted hover:text-ink transition cursor-pointer';
    }

    function executeJsonImportFromModal() {
      if (!state.isAdmin) return;
      const input = document.getElementById('jsonImportInput');
      const file = input?.files?.[0];
      if (!file) {
        showToast('Selecione um arquivo .json antes de importar.', 'error');
        return;
      }
      const mode = document.getElementById('jsonImportMode')?.value || 'merge';
      const reader = new FileReader();
      reader.onload = async e => {
        try {
          const parsed = JSON.parse(e.target.result);
          let books = [];
          let movies = [];

          if (Array.isArray(parsed)) {
            parsed.forEach(item => {
              if (item && typeof item === 'object') {
                if ('autor' in item || 'total_paginas' in item || 'genero_textual' in item) books.push(item);
                else movies.push(item);
              }
            });
          } else if (parsed && typeof parsed === 'object') {
            books = Array.isArray(parsed.bibliodeka) ? parsed.bibliodeka : (Array.isArray(parsed.biblio) ? parsed.biblio : []);
            movies = Array.isArray(parsed.filmodeka) ? parsed.filmodeka : (Array.isArray(parsed.filmo) ? parsed.filmo : []);
          }

          const res = await apiRequest('import_batch', {
            mode,
            target: 'both',
            bibliodeka: books,
            filmodeka: movies
          });
          await reloadFromDatabase();
          closeUnifiedImportModal();
          showToast(`Importado para o MySQL: ${res.importedBooks} livro(s) e ${res.importedMovies} obra(s)!`, 'success');
        } catch (err) {
          showToast(err.message || 'Erro ao importar JSON.', 'error');
        }
      };
      reader.readAsText(file);
    }

    function downloadCsvTemplate(category) {
      if (category === 'biblio') {
        const headers = [
          'Título', 'Status', 'Data de Início', 'Data de Término',
          'Gênero Textual', 'Gênero Temático', 'Autor', 'Nacionalidade',
          'Nota', 'Formato', 'Total de Páginas', 'Páginas Lidas',
          'Bookmark', 'Desafio', 'Link', 'Acervo Pessoal'
        ];
        const sample = [
          'Dom Casmurro', 'Finalizado', '2026-01-02', '2026-01-15',
          'Romance', 'Drama', 'Machado de Assis', 'Literatura Brasileira',
          '5', 'paperback', '256', '256',
          '256/256 páginas', 'Clássicos Nacionais', '', 'Sim'
        ];
        const csv = '\uFEFF' + headers.join(';') + '\n' + sample.map(v => `"${v}"`).join(';');
        triggerDownload(csv, 'modelo_bibliodeka.csv', 'text/csv;charset=utf-8;');
      } else {
        const headers = [
          'Título', 'Tipo', 'Ano de Estreia', 'Status', 'Assistido em',
          'Gênero Principal', 'Nota', 'Direção', 'Roteiro', 'Formato',
          'Canal', 'Desafio', 'Total de Episódios', 'Episódios Vistos',
          'Total Assistido', 'Temporada', 'Link', 'Acervo Pessoal'
        ];
        const sample = [
          'Central do Brasil', 'Longa Metragem', '1998', 'Visto', '2026-01-20',
          'Drama', '5', 'Walter Salles', 'João Emanuel Carneiro, Marcos Bernstein', 'Streaming',
          'Netflix', 'Cinema Nacional', '0', '0',
          '', 'Única', '', 'Sim'
        ];
        const csv = '\uFEFF' + headers.join(';') + '\n' + sample.map(v => `"${v}"`).join(';');
        triggerDownload(csv, 'modelo_filmodeka.csv', 'text/csv;charset=utf-8;');
      }
    }

    function normalizeHeaderKey(str) {
      return String(str || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_|_$/g, '');
    }

    function parseCsvRows(text) {
      const clean = text.replace(/^\uFEFF/, '');
      const firstLine = clean.split(/\r?\n/)[0] || '';
      const sep = (firstLine.match(/;/g) || []).length >= (firstLine.match(/,/g) || []).length ? ';' : ',';
      const rows = [];
      let row = [];
      let cur = '';
      let inQuotes = false;

      for (let i = 0; i < clean.length; i++) {
        const ch = clean[i];
        const next = clean[i + 1];
        if (ch === '"') {
          if (inQuotes && next === '"') {
            cur += '"';
            i++;
          } else {
            inQuotes = !inQuotes;
          }
        } else if (ch === sep && !inQuotes) {
          row.push(cur.trim());
          cur = '';
        } else if ((ch === '\n' || (ch === '\r' && next === '\n')) && !inQuotes) {
          if (ch === '\r') i++;
          row.push(cur.trim());
          if (row.some(cell => cell !== '')) rows.push(row);
          row = [];
          cur = '';
        } else {
          cur += ch;
        }
      }
      if (cur !== '' || row.length) {
        row.push(cur.trim());
        if (row.some(cell => cell !== '')) rows.push(row);
      }
      return rows;
    }

    function normalizeImportDate(val) {
      const s = String(val || '').trim();
      if (!s) return '';
      if (/^\d{4}-\d{2}-\d{2}$/.test(s)) return s;
      const br = s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
      if (br) return `${br[3]}-${br[2].padStart(2, '0')}-${br[1].padStart(2, '0')}`;
      return s;
    }

    function detectCsvCategory(normHeaders) {
      const biblioMarkers = ['autor', 'total_de_paginas', 'paginas_lidas', 'genero_textual', 'nacionalidade'];
      const filmoMarkers = ['direcao', 'roteiro', 'total_de_episodios', 'episodios_vistos', 'assistido_em', 'ano_de_estreia'];
      const bScore = biblioMarkers.filter(k => normHeaders.includes(k)).length;
      const fScore = filmoMarkers.filter(k => normHeaders.includes(k)).length;
      return fScore > bScore ? 'filmo' : 'biblio';
    }

    function previewCsvFile(event) {
      const file = event.target?.files?.[0];
      const preview = document.getElementById('csvPreviewBox');
      if (!file || !preview) return;
      const reader = new FileReader();
      reader.onload = e => {
        pendingCsvText = e.target.result || '';
        const rows = parseCsvRows(pendingCsvText);
        if (rows.length < 2) {
          preview.classList.remove('hidden');
          preview.innerHTML = `<span class="text-red-700 font-bold">O arquivo CSV precisa ter cabeçalho e pelo menos 1 linha de dados.</span>`;
          return;
        }
        const normHeaders = rows[0].map(normalizeHeaderKey);
        const target = document.getElementById('csvTargetCategory').value;
        const resolved = target === 'auto' ? detectCsvCategory(normHeaders) : target;
        preview.classList.remove('hidden');
        preview.innerHTML = `
          <div class="font-bold">Arquivo pronto: ${rows.length - 1} linha(s) encontrada(s)</div>
          <div>Destino identificado: <strong>${resolved === 'biblio' ? 'BiblioDeka (Livros)' : 'FilmoDeka (Audiovisual)'}</strong></div>
        `;
      };
      reader.readAsText(file);
    }

    async function executeCsvImport() {
      if (!state.isAdmin) return;
      if (!pendingCsvText) {
        showToast('Selecione um arquivo .csv primeiro.', 'error');
        return;
      }
      const rows = parseCsvRows(pendingCsvText);
      if (rows.length < 2) {
        showToast('Planilha CSV vazia ou sem registros.', 'error');
        return;
      }

      const normHeaders = rows[0].map(normalizeHeaderKey);
      const selectedTarget = document.getElementById('csvTargetCategory').value;
      const category = selectedTarget === 'auto' ? detectCsvCategory(normHeaders) : selectedTarget;
      const mode = document.getElementById('csvImportMode').value;

      const newItems = [];
      rows.slice(1).forEach(cells => {
        const rowObj = {};
        normHeaders.forEach((h, i) => { rowObj[h] = cells[i] ?? ''; });
        const titulo = (rowObj.titulo || rowObj.title || '').trim();
        if (!titulo) return;

        const acervoRaw = String(rowObj.acervo_pessoal || rowObj.acervo || '').trim().toLowerCase();
        const isAcervo = ['sim', 's', 'true', '1', 'yes', 'y', 'x'].includes(acervoRaw);

        if (category === 'biblio') {
          newItems.push({
            titulo,
            status: rowObj.status || 'Quero Ler',
            data_inicio: normalizeImportDate(rowObj.data_de_inicio || rowObj.data_inicio),
            data_termino: normalizeImportDate(rowObj.data_de_termino || rowObj.data_termino),
            genero_textual: rowObj.genero_textual || '',
            genero_tematico: rowObj.genero_tematico || '',
            autor: rowObj.autor || '',
            nacionalidade: rowObj.nacionalidade || '',
            nota: parseFloat(String(rowObj.nota || '0').replace(',', '.')) || 0,
            formato: rowObj.formato || 'paperback',
            total_paginas: parseInt(rowObj.total_de_paginas || rowObj.total_paginas) || 0,
            paginas_lidas: parseInt(rowObj.paginas_lidas) || 0,
            desafio: rowObj.desafio || '',
            link: rowObj.link || '',
            acervo_pessoal: isAcervo
          });
        } else {
          newItems.push({
            titulo,
            tipo: rowObj.tipo || 'Longa Metragem',
            ano: rowObj.ano_de_estreia || rowObj.ano ? parseInt(rowObj.ano_de_estreia || rowObj.ano) : '',
            status: rowObj.status || 'Quero Ver',
            assistido_em: normalizeImportDate(rowObj.assistido_em),
            genero: rowObj.genero_principal || rowObj.genero || '',
            nota: parseFloat(String(rowObj.nota || '0').replace(',', '.')) || 0,
            direcao: rowObj.direcao || '',
            roteiro: rowObj.roteiro || '',
            formato: rowObj.formato || 'Streaming',
            canal: rowObj.canal || '',
            desafio: rowObj.desafio || '',
            total_episodios: Math.max(0, parseInt(rowObj.total_de_episodios || rowObj.total_episodios) || 0),
            episodios_vistos: Math.max(0, parseInt(rowObj.episodios_vistos) || 0),
            temporada: rowObj.temporada || '',
            link: rowObj.link || '',
            acervo_pessoal: isAcervo
          });
        }
      });

      if (!newItems.length) {
        showToast('Nenhuma linha com título válido foi encontrada no CSV.', 'error');
        return;
      }

      try {
        const res = await apiRequest('import_batch', {
          mode,
          target: category,
          bibliodeka: category === 'biblio' ? newItems : [],
          filmodeka: category === 'filmo' ? newItems : []
        });
        await reloadFromDatabase();
        closeUnifiedImportModal();
        switchTab(category);
        showToast(`CSV importado para o MySQL: ${res.importedBooks + res.importedMovies} registro(s)!`, 'success');
      } catch (err) {
        showToast(err.message, 'error');
      }
    }

    function triggerDownload(content, filename, mime) {
      const blob = new Blob([content], { type: mime });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    }

    // =========================================================================
    // UTILITÁRIOS
    // =========================================================================
    function todayISO() {
      return new Date().toISOString().slice(0, 10);
    }

    function formatDateBR(iso) {
      if (!iso || !iso.includes('-')) return iso || '';
      const [y, m, d] = iso.split('-');
      return `${d}/${m}/${y}`;
    }

    function escapeHtml(str) {
      return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function showToast(message, type = 'info') {
      const container = document.getElementById('toastContainer');
      if (!container) return;
      const colors = {
        success: 'bg-emerald-900 text-white border-emerald-700',
        error: 'bg-red-900 text-white border-red-700',
        info: 'bg-ink text-white border-stone-700'
      };
      const el = document.createElement('div');
      el.className = `px-4 py-2.5 rounded-xl border shadow-lg text-xs font-semibold flex items-center gap-2 transition-all ${colors[type] || colors.info}`;
      el.innerHTML = `<i class="fa-solid ${type === 'success' ? 'fa-circle-check' : type === 'error' ? 'fa-circle-exclamation' : 'fa-circle-info'}"></i><span>${escapeHtml(message)}</span>`;
      container.appendChild(el);
      setTimeout(() => {
        el.style.opacity = '0';
        setTimeout(() => el.remove(), 300);
      }, 3200);
    }
  </script>
</body>
</html>