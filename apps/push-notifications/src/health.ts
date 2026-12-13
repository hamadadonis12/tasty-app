import { createServer, type Server } from 'node:http';

/**
 * GET /health: 200 while the service is reading Kafka, 503 otherwise.
 * GET /status: what the service tells the API every minute (src/status.ts):
 * running or not, which providers have keys, counts since start. No secrets.
 */
export function startHealthServer(port: number, healthy: () => boolean, status?: () => unknown): Server {
  const server = createServer((req, res) => {
    if (req.method === 'GET' && req.url === '/health') {
      const ok = healthy();
      res.writeHead(ok ? 200 : 503, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ status: ok ? 'ok' : 'unavailable' }));
      return;
    }
    if (req.method === 'GET' && req.url === '/status' && status) {
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify(status()));
      return;
    }
    res.writeHead(404).end();
  });
  server.listen(port);
  return server;
}
