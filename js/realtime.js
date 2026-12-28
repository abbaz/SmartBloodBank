// Authenticated live notifications. Events contain no clinical data; pages reload
// authoritative data through their existing, role-scoped PHP APIs.
(() => {
  if (window.__sbbRealtimeStarted || !window.WebSocket || !window.fetch) return;
  window.__sbbRealtimeStarted = true;
  let stopped = false; let retry = 500; let socket = null; let timer = null;
  async function connect() {
    if (stopped || !getSession()) return;
    try {
      const response = await fetch('api/socket-ticket.php', { credentials: 'same-origin', cache: 'no-store' });
      const data = await response.json();
      if (!response.ok || !data.success || !data.ticket) throw new Error(data.message || 'Ticket unavailable');
      const scheme = location.protocol === 'https:' ? 'wss:' : 'ws:';
      const configuredUrl = document.querySelector('meta[name="sbb-websocket-url"]')?.content.trim();
      const baseUrl = configuredUrl || `${scheme}//${location.hostname}:8765`;
      const ws = new WebSocket(`${baseUrl.replace(/\/$/, '')}/ws?ticket=${encodeURIComponent(data.ticket)}`);
      socket = ws;
      ws.onopen = () => { retry = 500; window.dispatchEvent(new CustomEvent('sbb:connection', { detail: { connected: true } })); };
      ws.onmessage = (message) => {
        try {
          const event = JSON.parse(message.data);
          if (typeof event.type === 'string') window.dispatchEvent(new CustomEvent('sbb:realtime', { detail: event }));
        } catch { /* Ignore malformed server frames. */ }
      };
      ws.onclose = () => {
        window.dispatchEvent(new CustomEvent('sbb:connection', { detail: { connected: false } }));
        if (!stopped) { timer = setTimeout(connect, retry); retry = Math.min(10000, retry * 2); }
      };
      ws.onerror = () => ws.close();
    } catch {
      if (!stopped) { timer = setTimeout(connect, retry); retry = Math.min(10000, retry * 2); }
    }
  }
  window.addEventListener('beforeunload', () => { stopped = true; clearTimeout(timer); socket?.close(); }, { once: true });
  connect();
})();
