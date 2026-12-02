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
