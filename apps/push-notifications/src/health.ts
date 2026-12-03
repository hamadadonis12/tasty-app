import { createServer, type Server } from 'node:http';

/** GET /health: 200 while the service is reading Kafka, 503 otherwise. */
export function startHealthServer(port: number, healthy: () => boolean): Server {
  const server = createServer((req, res) => {
    if (req.method === 'GET' && req.url === '/health') {
      const ok = healthy();
      res.writeHead(ok ? 200 : 503, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ status: ok ? 'ok' : 'unavailable' }));
      return;
    }
    res.writeHead(404).end();
  });
  server.listen(port);
  return server;
}
