import { buildSenders, loadConfig } from './config.ts';
import { startHealthServer } from './health.ts';
import { jsonLogger } from './log.ts';
import { startService } from './service.ts';

const log = jsonLogger();

try {
  const config = loadConfig();
  const service = await startService({ config, senders: buildSenders(config, log), log });
  const health = startHealthServer(config.healthPort, service.healthy);

  const shutdown = async (signal: string) => {
    log.info('stopping', { signal });
    health.close();
    await service.stop();
    process.exit(0);
  };
  process.once('SIGTERM', () => void shutdown('SIGTERM'));
  process.once('SIGINT', () => void shutdown('SIGINT'));
} catch (e) {
  log.error('could not start', { error: e instanceof Error ? e.message : String(e) });
  process.exit(1);
}
