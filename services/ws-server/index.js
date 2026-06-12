'use strict';
/**
 * CRM WebSocket Server
 * Port: 8082 (proxied through IIS as wss://admin.hijamarket.com/ws)
 *
 * Channels:
 *   quotes   — live bid/ask/spread for subscribed symbols (polled from MT5 every 500ms)
 *   account  — balance/equity/margin for a specific MT5 login (every 2s)
 *   orders   — open position changes for a specific login (every 2s)
 */

// Load .env manually (no dotenv dependency needed)
try {
  const fs = require('fs');
  const envPath = 'c:\\crm\\.env';
  if (fs.existsSync(envPath)) {
    fs.readFileSync(envPath, 'utf8').split('\n').forEach(line => {
      const clean = line.trim();
      if (!clean || clean.startsWith('#') || !clean.includes('=')) return;
      const [k, ...v] = clean.split('=');
      if (k && !process.env[k]) process.env[k] = v.join('=').trim();
    });
  }
} catch {}

const { WebSocketServer } = require('ws');
const { verifyToken }     = require('./auth');
const mt5                 = require('./mt5');

const PORT = process.env.WS_PORT || 8082;
const wss  = new WebSocketServer({ port: PORT });

// ── State ──────────────────────────────────────────────────────────────────
// Map<symbol, { bid, ask, spread, ts }> — shared cache, updated by quoter
const quoteCache = new Map();

// Set of symbols currently being polled
const watchedSymbols = new Set();

// Set<{login, sockets}> being watched for account/order updates
const accountWatchers = new Map(); // login → Set<ws>

// ── Quote Poller (every 500ms) ─────────────────────────────────────────────
async function pollQuotes() {
  if (watchedSymbols.size === 0) return;

  for (const symbol of watchedSymbols) {
    const tick = await mt5.getSymbolPrice(symbol);
    if (!tick) continue;

    const entry = {
      symbol,
      bid:    tick.bid    ?? tick.Bid    ?? 0,
      ask:    tick.ask    ?? tick.Ask    ?? 0,
      spread: tick.spread ?? ((tick.ask ?? 0) - (tick.bid ?? 0)).toFixed(5),
      high:   tick.high   ?? tick.High   ?? 0,
      low:    tick.low    ?? tick.Low    ?? 0,
      change: tick.change ?? tick.Change ?? 0,
      changePct: tick.changePct ?? 0,
      ts: Date.now(),
    };

    const prev = quoteCache.get(symbol);
    // Only push if price changed
    if (!prev || prev.bid !== entry.bid || prev.ask !== entry.ask) {
      quoteCache.set(symbol, entry);
      broadcast('quotes', entry, symbol);
    }
  }
}

setInterval(pollQuotes, 500);

// ── Account Poller (every 2s) ─────────────────────────────────────────────
async function pollAccounts() {
  for (const [login, sockets] of accountWatchers) {
    if (sockets.size === 0) { accountWatchers.delete(login); continue; }

    // Account stats
    const acct = await mt5.getAccount(login);
    if (acct) {
      const payload = {
        login,
        balance:      acct.balance     ?? acct.Balance     ?? 0,
        equity:       acct.equity      ?? acct.Equity      ?? 0,
        margin:       acct.usedMargin  ?? acct.Margin      ?? 0,
        free_margin:  acct.freeMargin  ?? acct.FreeMargin  ?? 0,
        margin_level: acct.marginLevel ?? acct.MarginLevel ?? 0,
      };
      broadcastToSet(sockets, 'account', payload);
    }

    // Open positions
    const positions = await mt5.getPositions(login);
    broadcastToSet(sockets, 'orders', { login, positions });
  }
}

setInterval(pollAccounts, 2000);

// ── Broadcast helpers ──────────────────────────────────────────────────────
function send(ws, channel, data) {
  if (ws.readyState !== ws.OPEN) return;
  try { ws.send(JSON.stringify({ channel, data })); } catch {}
}

function broadcast(channel, data, symbol) {
  for (const ws of wss.clients) {
    if (ws.readyState !== ws.OPEN) continue;
    if (symbol && !ws._subscribedSymbols?.has(symbol)) continue;
    send(ws, channel, data);
  }
}

function broadcastToSet(sockets, channel, data) {
  for (const ws of sockets) send(ws, channel, data);
}

// ── Connection Handler ─────────────────────────────────────────────────────
wss.on('connection', (ws, req) => {
  // Extract token from query string
  const url    = new URL(req.url, 'http://localhost');
  const token  = url.searchParams.get('token');
  const payload = verifyToken(token);

  if (!payload || payload.type !== 'access') {
    ws.send(JSON.stringify({ channel: 'error', data: { message: 'Unauthorized' } }));
    ws.close(4001, 'Unauthorized');
    return;
  }

  ws._clientId         = payload.sub;
  ws._subscribedSymbols = new Set();
  ws._watchedLogins    = new Set();

  // Heartbeat: close if client goes silent for 45s
  ws._alive = true;
  ws.on('pong', () => { ws._alive = true; });

  ws.send(JSON.stringify({ channel: 'connected', data: { clientId: payload.sub } }));

  ws.on('message', (raw) => {
    let msg;
    try { msg = JSON.parse(raw); } catch { return; }

    if (msg.action === 'pong') { ws._alive = true; return; }

    if (msg.action === 'subscribe') {
      if (msg.channel === 'quotes' && Array.isArray(msg.symbols)) {
        msg.symbols.forEach(sym => {
          ws._subscribedSymbols.add(sym);
          watchedSymbols.add(sym);
          // Send cached quote immediately if available
          const cached = quoteCache.get(sym);
          if (cached) send(ws, 'quotes', cached);
        });
      }

      if ((msg.channel === 'account' || msg.channel === 'orders') && msg.login) {
        const login = parseInt(msg.login);
        ws._watchedLogins.add(login);
        if (!accountWatchers.has(login)) accountWatchers.set(login, new Set());
        accountWatchers.get(login).add(ws);
      }
    }

    if (msg.action === 'unsubscribe') {
      if (msg.channel === 'quotes' && Array.isArray(msg.symbols)) {
        msg.symbols.forEach(sym => ws._subscribedSymbols.delete(sym));
      }
    }
  });

  ws.on('close', () => {
    // Clean up account watchers
    for (const login of ws._watchedLogins ?? []) {
      accountWatchers.get(login)?.delete(ws);
    }
    // Don't remove symbols from watchedSymbols — other clients may need them
  });

  ws.on('error', () => {});
});

// Ping all clients every 30s to detect stale connections
setInterval(() => {
  for (const ws of wss.clients) {
    if (!ws._alive) { ws.terminate(); continue; }
    ws._alive = false;
    try { ws.ping(); } catch {}
  }
}, 30_000);

console.log(`[WS] Server running on ws://localhost:${PORT}`);
console.log(`[WS] MT5 API: ${process.env.MT5_API_URL || 'http://localhost:5199'}`);
