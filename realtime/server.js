'use strict';

const http = require('node:http');
const crypto = require('node:crypto');
const { WebSocketServer, WebSocket } = require('ws');

const secret = process.env.SBB_SOCKET_SECRET || '';
if (secret.length < 32) throw new Error('Set SBB_SOCKET_SECRET to a random value of at least 32 characters.');
const wsPort = Number(process.env.SBB_SOCKET_PORT || 8765);
const clients = new Set();

function safeEqualText(a, b) {
  const left = Buffer.from(String(a)); const right = Buffer.from(String(b));
  return left.length === right.length && crypto.timingSafeEqual(left, right);
}
function decodeTicket(ticket) {
  const [body, signature, extra] = String(ticket || '').split('.');
  if (!body || !signature || extra) return null;
  const expected = crypto.createHmac('sha256', secret).update(body).digest('base64url');
  if (!safeEqualText(signature, expected)) return null;
  try {
    const data = JSON.parse(Buffer.from(body, 'base64url').toString('utf8'));
    if (!Number.isInteger(data.userId) || data.userId < 1 || !Number.isInteger(data.facilityId) || data.facilityId < 1) return null;
    if (!['ADMIN', 'STAFF', 'LAB_TECHNICIAN', 'HOSPITAL_REQUESTER', 'USER'].includes(data.role)) return null;
    if (!Number.isInteger(data.exp) || data.exp <= Math.floor(Date.now() / 1000)) return null;
    return data;
  } catch { return null; }
}

const server = http.createServer((req, res) => {
  if (req.method === 'GET' && req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    return res.end(JSON.stringify({ ok: true, clients: clients.size }));
  }
  res.writeHead(404); res.end();
});
const wss = new WebSocketServer({ noServer: true, maxPayload: 2048, perMessageDeflate: false });
server.on('upgrade', (req, socket, head) => {
  const url = new URL(req.url, 'http://127.0.0.1');
  if (url.pathname !== '/ws') return socket.destroy();
  try {
    const origin = new URL(req.headers.origin || '');
    const requestHost = new URL(`http://${req.headers.host || ''}`);
    if (!['http:', 'https:'].includes(origin.protocol) || origin.hostname !== requestHost.hostname) return socket.destroy();
  } catch { return socket.destroy(); }
  const user = decodeTicket(url.searchParams.get('ticket'));
  if (!user) { socket.write('HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n'); return socket.destroy(); }
  wss.handleUpgrade(req, socket, head, (ws) => {
    ws.user = user; clients.add(ws);
    const ms = Math.max(1, user.exp * 1000 - Date.now());
    const expiry = setTimeout(() => ws.close(4001, 'Refresh authentication'), ms);
    expiry.unref();
    ws.on('close', () => { clearTimeout(expiry); clients.delete(ws); });
    ws.on('message', (message) => {
      if (String(message).length > 128) ws.close(1009, 'Message too large');
      else { try { if (JSON.parse(String(message)).type !== 'ping') ws.close(1008, 'Client messages are not supported'); } catch { ws.close(1008, 'Invalid message'); } }
    });
    ws.send(JSON.stringify({ type: 'connected', expiresAt: user.exp }));
  });
});
server.listen(wsPort, '127.0.0.1');

// PHP publishes signed events over this loopback-only listener.
const publisher = http.createServer((req, res) => {
  if (req.method !== 'POST' || req.url !== '/publish') { res.writeHead(404); return res.end(); }
  let raw = ''; req.setEncoding('utf8');
  req.on('data', chunk => { raw += chunk; if (raw.length > 32768) req.destroy(); });
  req.on('end', () => {
    const supplied = req.headers['x-sbb-signature'] || '';
    const expected = crypto.createHmac('sha256', secret).update(raw).digest('hex');
    if (!safeEqualText(supplied, expected)) { res.writeHead(401); return res.end(); }
    let data;
    try { data = JSON.parse(raw); } catch { res.writeHead(400); return res.end(); }
    if (!Array.isArray(data.events) || data.events.length > 32) { res.writeHead(422); return res.end(); }
    for (const event of data.events) {
      if (!event || typeof event.type !== 'string' || !Number.isInteger(event.facilityId)) continue;
      for (const client of clients) {
        const directUserUpdate = ['donorportal.changed', 'profile.changed'].includes(event.type) && Number(event.targetUserId) === client.user.userId;
        if (client.readyState !== WebSocket.OPEN || (client.user.facilityId !== event.facilityId && !directUserUpdate)) continue;
        if (!recipientAllowed(event.type, client.user, event)) continue;
        client.send(JSON.stringify({ type: event.type, entityId: Number(event.entityId) || 0, at: Date.now() }));
      }
    }
    res.writeHead(202); res.end('accepted');
  });
});
function recipientAllowed(type, user, event) {
  const role = user.role;
  const staff = ['ADMIN', 'STAFF']; const lab = [...staff, 'LAB_TECHNICIAN'];
  if (type === 'accounts.changed') return role === 'ADMIN';
  if (type === 'orders.changed') {
    if (staff.includes(role)) return true;
    return role === 'HOSPITAL_REQUESTER' && Boolean(event.hospitalInstitutionId) && user.institutionId === event.hospitalInstitutionId;
  }
  if (type === 'inventory.changed' || type === 'lab.changed') return lab.includes(role);
  if (type === 'donorqueue.changed' || type === 'donors.changed') return staff.includes(role);
  if (type === 'appointments.changed') return [...staff, 'USER'].includes(role);
  if (type === 'donorportal.changed') {
    if (role !== 'USER') return false;
    return Number(event.targetUserId) === Number(user.userId) || Number(event.actorId) === Number(user.userId);
  }
  if (type === 'dashboard.changed') return staff.includes(role);
  if (type === 'audit.changed') return staff.includes(role);
  if (type === 'profile.changed') return Number(event.targetUserId) === Number(user.userId) || Number(event.actorId) === Number(user.userId);
  return false;
}
publisher.listen(8766, '127.0.0.1');
console.log(`Smart Blood Bank WebSocket relay listening on ${wsPort}`);
