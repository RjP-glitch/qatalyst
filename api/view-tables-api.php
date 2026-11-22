<?php
/**
 * api.php — evaluation_db Schema API
 * Connects to your MySQL/MariaDB database and returns live schema info.
 *
 * USAGE (authenticated SDO administrators):
 *   GET api.php?action=tables          → list all tables
 *   GET api.php?action=columns&table=X → columns for table X
 *   GET api.php?action=relations       → all foreign key relations
 *   GET api.php?action=schema          → full schema dump (tables + relations)
 *   GET api.php?action=count&table=X   → row count for table X
 *
 */

// SECURITY: Secure CORS configuration
require_once dirname(__DIR__) . '/config/security.php';
setCorsHeaders();
setSecurityHeaders();
handlePreflight();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/auth_middleware.php';

$user = authenticate('sdo_personnel');
if (!$user || ($user['role'] ?? '') !== 'admin') {
    http_response_code($user ? 403 : 401);
    echo json_encode(['error' => $user ? 'Access denied.' : 'Unauthorized.']);
    exit;
}

// ============================================================
// HELPERS
// ============================================================

/** Return all table names in the database */
function getTables(PDO $pdo): array {
    $stmt = $pdo->query("SHOW TABLES");
    return array_map(fn($r) => array_values($r)[0], $stmt->fetchAll());
}

/** Return column definitions for a given table */
function getColumns(PDO $pdo, string $table): array {
    $stmt = $pdo->prepare("SHOW FULL COLUMNS FROM `$table`");
    $stmt->execute();
    $rows = $stmt->fetchAll();
    return array_map(function($r) {
        return [
            'name'      => $r['Field'],
            'type'      => $r['Type'],
            'nullable'  => $r['Null'] === 'YES',
            'key'       => $r['Key'],   // PRI, MUL, UNI
            'default'   => $r['Default'],
            'extra'     => $r['Extra'],
            'comment'   => $r['Comment'],
        ];
    }, $rows);
}

/** Return all foreign key relations in the database */
function getRelations(PDO $pdo): array {
    $sql = "
        SELECT
            kcu.TABLE_NAME          AS from_table,
            kcu.COLUMN_NAME         AS from_col,
            kcu.REFERENCED_TABLE_NAME  AS to_table,
            kcu.REFERENCED_COLUMN_NAME AS to_col,
            rc.DELETE_RULE          AS on_delete,
            rc.UPDATE_RULE          AS on_update,
            kcu.CONSTRAINT_NAME     AS constraint_name
        FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu
        JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
            ON rc.CONSTRAINT_NAME   = kcu.CONSTRAINT_NAME
            AND rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
        WHERE kcu.TABLE_SCHEMA = :db
            AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
        ORDER BY kcu.TABLE_NAME, kcu.COLUMN_NAME
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':db' => DB_NAME]);
    return $stmt->fetchAll();
}

/** Row count for a table */
function getRowCount(PDO $pdo, string $table): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `$table`");
    $stmt->execute();
    return (int)$stmt->fetchColumn();
}

/** Full schema: tables with columns, row counts, and relations */
function getFullSchema(PDO $pdo): array {
    $tables = getTables($pdo);
    $relations = getRelations($pdo);
    $schema = [];

    foreach ($tables as $tname) {
        $schema[$tname] = [
            'columns'   => getColumns($pdo, $tname),
            'row_count' => getRowCount($pdo, $tname),
        ];
    }

    return [
        'database'  => DB_NAME,
        'tables'    => $schema,
        'relations' => $relations,
        'generated' => date('c'),
    ];
}

// ============================================================
// ROUTER
// ============================================================
$action = $_GET['action'] ?? 'schema';
$table  = isset($_GET['table']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['table']) : null;

$pdo = getDB();

switch ($action) {
    case 'tables':
        echo json_encode(['tables' => getTables($pdo)]);
        break;

    case 'columns':
        if (!$table) { http_response_code(400); echo json_encode(['error' => 'Missing table param']); break; }
        echo json_encode(['table' => $table, 'columns' => getColumns($pdo, $table)]);
        break;

    case 'relations':
        echo json_encode(['relations' => getRelations($pdo)]);
        break;

    case 'count':
        if (!$table) { http_response_code(400); echo json_encode(['error' => 'Missing table param']); break; }
        echo json_encode(['table' => $table, 'count' => getRowCount($pdo, $table)]);
        break;

    case 'schema':
    default:
        echo json_encode(getFullSchema($pdo), JSON_PRETTY_PRINT);
        break;
}
?>
