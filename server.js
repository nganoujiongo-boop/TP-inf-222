// ============================================================
// SERVEUR NODE.JS DU JEU SONGHO — server.js
// Remplace server.php pour déploiement sur Render
// ============================================================

const express = require("express");
const fs = require("fs");
const path = require("path");

const app = express();
const PORT = process.env.PORT || 3000;
const GAMES_FILE = path.join(__dirname, "games.json");

// ---- Middleware ----
app.use(express.json());
app.use(express.static(__dirname)); // sert index.html, engine.js, etc.
app.use((req, res, next) => {
  res.header("Access-Control-Allow-Origin", "*");
  res.header("Access-Control-Allow-Methods", "POST, GET, OPTIONS");
  res.header("Access-Control-Allow-Headers", "Content-Type");
  if (req.method === "OPTIONS") return res.sendStatus(200);
  next();
});

// ---- Stockage JSON ----
function loadGames() {
  if (!fs.existsSync(GAMES_FILE)) return {};
  try {
    return JSON.parse(fs.readFileSync(GAMES_FILE, "utf8")) || {};
  } catch {
    return {};
  }
}

function saveGames(games) {
  fs.writeFileSync(GAMES_FILE, JSON.stringify(games, null, 2));
}

function generateCode() {
  const chars = "ABCDEFGHJKMNPQRSTUVWXYZ23456789";
  let code = "";
  for (let i = 0; i < 6; i++) {
    code += chars[Math.floor(Math.random() * chars.length)];
  }
  return code;
}

// ---- État initial ----
function createInitialState(startingPlayer = "south") {
  return {
    board: {
      north: [5, 5, 5, 5, 5, 5, 5],
      south: [5, 5, 5, 5, 5, 5, 5],
    },
    scores: { north: 0, south: 0 },
    currentPlayer: startingPlayer,
    status: "playing",
    winner: null,
    reason: null,
    moveNumber: 0,
    history: [],
  };
}

// ---- Route principale AJAX ----
app.all("/server.php", (req, res) => {
  const input = req.method === "POST" ? req.body : req.query;
  const action = input.action || "";
  res.setHeader("Content-Type", "application/json");

  const games = loadGames();

  switch (action) {

    case "create": {
      let code = generateCode();
      while (games[code]) code = generateCode();
      games[code] = {
        code,
        north: null,
        south: null,
        creator: input.playerName || "Joueur",
        state: createInitialState("south"),
        createdAt: Date.now(),
        lastMove: Date.now(),
      };
      saveGames(games);
      return res.json({ ok: true, code, role: "north" });
    }

    case "join": {
      const code = (input.code || "").toUpperCase().trim();
      if (!games[code]) return res.json({ ok: false, error: "Code de partie invalide." });
      if (games[code].south !== null) return res.json({ ok: false, error: "La partie est complète." });
      games[code].south = input.playerName || "Joueur 2";
      games[code].north = games[code].creator;
      saveGames(games);
      return res.json({ ok: true, code, role: "south" });
    }

    case "state": {
      const code = (input.code || "").toUpperCase().trim();
      if (!games[code]) return res.json({ ok: false, error: "Partie introuvable." });
      const game = games[code];
      return res.json({
        ok: true,
        state: game.state,
        north: game.north,
        south: game.south,
        bothReady: game.north !== null && game.south !== null,
        lastMove: game.lastMove,
      });
    }

    case "move": {
      const code = (input.code || "").toUpperCase().trim();
      const player = input.player || "";
      const pitIndex = parseInt(input.pitIndex ?? -1);
      if (!games[code]) return res.json({ ok: false, error: "Partie introuvable." });
      const game = games[code];
      if (game.state.status !== "playing") return res.json({ ok: false, error: "Partie terminée." });
      if (game.state.currentPlayer !== player) return res.json({ ok: false, error: "Ce n'est pas votre tour." });
      if (!game.north || !game.south) return res.json({ ok: false, error: "En attente du deuxième joueur." });
      games[code].pendingMove = { player, pitIndex };
      games[code].lastMove = Date.now();
      saveGames(games);
      return res.json({ ok: true, pendingMove: games[code].pendingMove });
    }

    case "commit": {
      const code = (input.code || "").toUpperCase().trim();
      const newState = input.state;
      if (!games[code] || !newState) return res.json({ ok: false, error: "Données invalides." });
      const total =
        newState.board.north.reduce((a, b) => a + b, 0) +
        newState.board.south.reduce((a, b) => a + b, 0) +
        newState.scores.north +
        newState.scores.south;
      if (total !== 70) return res.json({ ok: false, error: `Invariant cassé : ${total} graines au lieu de 70.` });
      games[code].state = newState;
      games[code].pendingMove = null;
      games[code].lastMove = Date.now();
      saveGames(games);
      return res.json({ ok: true });
    }

    case "lobby": {
      const now = Date.now();
      const lobby = Object.values(games)
        .filter((g) => g.south === null && now - g.createdAt < 3600000)
        .map((g) => ({ code: g.code, creator: g.creator, createdAt: g.createdAt }));
      return res.json({ ok: true, games: lobby });
    }

    default:
      return res.json({ ok: false, error: "Action inconnue : " + action });
  }
});

// ---- Démarrage ----
app.listen(PORT, () => {
  console.log(`Serveur Songho démarré sur le port ${PORT}`);
});
