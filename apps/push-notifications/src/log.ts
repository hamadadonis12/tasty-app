/** One JSON object per line, for the server's log collection. */
export interface Logger {
  info(message: string, context?: Record<string, unknown>): void;
  warn(message: string, context?: Record<string, unknown>): void;
  error(message: string, context?: Record<string, unknown>): void;
}

export const jsonLogger = (write: (line: string) => void = (l) => process.stdout.write(l + '\n')): Logger => {
  const line = (level: string) => (message: string, context: Record<string, unknown> = {}) =>
    write(JSON.stringify({ time: new Date().toISOString(), level, service: 'push-notifications', message, ...context }));
  return { info: line('info'), warn: line('warn'), error: line('error') };
};

export const silentLogger: Logger = { info() {}, warn() {}, error() {} };

/** Every line from the returned logger also carries the given fields. */
export const withContext = (log: Logger, context: Record<string, unknown>): Logger => {
  const fields = Object.fromEntries(Object.entries(context).filter(([, v]) => v !== undefined));
  return {
    info: (message, extra = {}) => log.info(message, { ...fields, ...extra }),
    warn: (message, extra = {}) => log.warn(message, { ...fields, ...extra }),
    error: (message, extra = {}) => log.error(message, { ...fields, ...extra }),
  };
};
