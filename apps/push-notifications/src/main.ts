import { buildSenders, loadConfig } from './config.ts';
import { startHealthServer } from './health.ts';
import { jsonLogger } from './log.ts';
import { limitAll } from './rate-limit.ts';
import { noReporter, sentryReporter, type ErrorReporter } from './sentry.ts';
import { startService } from './service.ts';
import { providersOf, StatusBoard } from './status.ts';

const log = jsonLogger();
let reporter: ErrorReporter = noReporter;

try {
  const config = loadConfig();
  reporter = sentryReporter({ ...config.sentry, onFailure: (reason) => log.warn('error report not sent', { reason }) });
  if (reporter.enabled) log.info('error reports go to Sentry', { release: config.sentry.release });
  process.on('unhandledRejection', (e) => void reporter.capture(e));

  const built = buildSenders(config, log);
  const status = new StatusBoard(providersOf(config, built));
  const service = await startService({ config, senders: limitAll(built, config.maxPerSecond), log, reporter, status });
  const health = startHealthServer(config.healthPort, service.healthy, () => status.snapshot(service.healthy()));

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
  await reporter.capture(e);
  process.exit(1);
}
