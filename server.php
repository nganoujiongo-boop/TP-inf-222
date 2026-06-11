<?php
// ============================================================
// SERVEUR AJAX DU JEU SONGHO — server.php
// Hébergement : XAMPP (PHP 7+)
// Toutes les requêtes passent par ce fichier.
// ============================================================

session_start();
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ---- Lecture de la requête ----
$input = json_decode(file_get_contents("php://input"), true);
$action = $input['action'] ?? $_GET['action'] ?? '';

// ---- Stockage des parties en fichier JSON ----
define('GAMES_FILE', __DIR__ . '/games.json');

function loadGames() {
    if (!file_exists(GAMES_FILE)) return [];
    $content = file_get_contents(GAMES_FILE);
    return json_decode($content, true) ?: [];
}

function saveGames($games) {
    file_put_contents(GAMES_FILE, json_encode($games, JSON_PRETTY_PRINT));
}

function generateCode() {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 6; $i++) $code .= $chars[random_int(0, strlen($chars)-1)];
    return $code;
}

// ---- ÉTAT INITIAL DU JEU (logique PHP) ----
function createInitialState($startingPlayer = 'south') {
    return [
        'board' => [
            'north' => [5,5,5,5,5,5,5],
            'south' => [5,5,5,5,5,5,5]
        ],
        'scores'        => ['north' => 0, 'south' => 0],
        'currentPlayer' => $startingPlayer,
        'status'        => 'playing',
        'winner'        => null,
        'reason'        => null,
        'moveNumber'    => 0,
        'history'       => []
    ];
}

// ---- ACTIONS ----

switch ($action) {

    // --- Créer une partie ---
    case 'create':
        $games = loadGames();
        $code = generateCode();
        while (isset($games[$code])) $code = generateCode();

        $games[$code] = [
            'code'      => $code,
            'north'     => null,
            'south'     => null,
            'creator'   => $input['playerName'] ?? 'Joueur',
            'state'     => createInitialState('south'),
            'createdAt' => time(),
            'lastMove'  => time()
        ];
        saveGames($games);
        echo json_encode(['ok' => true, 'code' => $code, 'role' => 'north']);
        break;

    // --- Rejoindre une partie ---
    case 'join':
        $code = strtoupper(trim($input['code'] ?? ''));
        $games = loadGames();
        if (!isset($games[$code])) {
            echo json_encode(['ok' => false, 'error' => 'Code de partie invalide.']);
            break;
        }
        $game = $games[$code];
        if ($game['south'] !== null) {
            echo json_encode(['ok' => false, 'error' => 'La partie est complète.']);
            break;
        }
        $games[$code]['south'] = $input['playerName'] ?? 'Joueur 2';
        $games[$code]['north'] = $game['creator'];
        saveGames($games);
        echo json_encode(['ok' => true, 'code' => $code, 'role' => 'south']);
        break;

    // --- Lire l'état de la partie ---
    case 'state':
        $code = strtoupper(trim($input['code'] ?? $_GET['code'] ?? ''));
        $games = loadGames();
        if (!isset($games[$code])) {
            echo json_encode(['ok' => false, 'error' => 'Partie introuvable.']);
            break;
        }
        $game = $games[$code];
        echo json_encode([
            'ok'       => true,
            'state'    => $game['state'],
            'north'    => $game['north'],
            'south'    => $game['south'],
            'bothReady'=> ($game['north'] !== null && $game['south'] !== null),
            'lastMove' => $game['lastMove']
        ]);
        break;

    // --- Jouer un coup ---
    case 'move':
        $code   = strtoupper(trim($input['code'] ?? ''));
        $player = $input['player'] ?? '';
        $pit    = intval($input['pitIndex'] ?? -1);
        $games  = loadGames();

        if (!isset($games[$code])) {
            echo json_encode(['ok' => false, 'error' => 'Partie introuvable.']);
            break;
        }
        $game = $games[$code];
        if ($game['state']['status'] !== 'playing') {
            echo json_encode(['ok' => false, 'error' => 'Partie terminée.']);
            break;
        }
        if ($game['state']['currentPlayer'] !== $player) {
            echo json_encode(['ok' => false, 'error' => "Ce n'est pas votre tour."]);
            break;
        }
        if ($game['north'] === null || $game['south'] === null) {
            echo json_encode(['ok' => false, 'error' => "En attente du deuxième joueur."]);
            break;
        }

        // Le moteur de jeu est en JavaScript ; on appelle Node.js pour appliquer le coup.
        // Fallback : on transmet l'état au client et le client calcule avec engine.js.
        // Pour PHP pur, on enregistre le coup et le client recalcule.
        // Architecture retenue : le SERVEUR stocke l'état,
        // mais le calcul est délégué à Node si disponible, sinon au client.

        // Solution robuste pour XAMPP sans Node :
        // On stocke le "coup demandé" et chaque client recalcule via engine.js
        // puis soumet le nouvel état (approche optimiste côté client).
        $games[$code]['pendingMove'] = ['player' => $player, 'pitIndex' => $pit];
        $games[$code]['lastMove'] = time();
        saveGames($games);
        echo json_encode(['ok' => true, 'pendingMove' => $games[$code]['pendingMove']]);
        break;

    // --- Valider et enregistrer l'état après coup (calculé côté client) ---
    case 'commit':
        $code     = strtoupper(trim($input['code'] ?? ''));
        $newState = $input['state'] ?? null;
        $games    = loadGames();

        if (!isset($games[$code]) || !$newState) {
            echo json_encode(['ok' => false, 'error' => 'Données invalides.']);
            break;
        }

        // Vérification basique : invariant des 70 graines
        $total = array_sum($newState['board']['north'])
               + array_sum($newState['board']['south'])
               + $newState['scores']['north']
               + $newState['scores']['south'];
        if ($total !== 70) {
            echo json_encode(['ok' => false, 'error' => "Invariant cassé : $total graines au lieu de 70."]);
            break;
        }

        $games[$code]['state']       = $newState;
        $games[$code]['pendingMove'] = null;
        $games[$code]['lastMove']    = time();
        saveGames($games);
        echo json_encode(['ok' => true]);
        break;

    // --- Lister les parties en attente ---
    case 'lobby':
        $games = loadGames();
        $lobby = [];
        foreach ($games as $code => $game) {
            if ($game['south'] === null && (time() - $game['createdAt']) < 3600) {
                $lobby[] = ['code' => $code, 'creator' => $game['creator'], 'createdAt' => $game['createdAt']];
            }
        }
        echo json_encode(['ok' => true, 'games' => $lobby]);
        break;

    default:
        echo json_encode(['ok' => false, 'error' => 'Action inconnue : ' . htmlspecialchars($action)]);
}
?>
