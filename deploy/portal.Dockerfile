# TastyLife Admin and TastyLife Restaurant Portal - one Dockerfile, two images.
#
#   docker build -f deploy/portal.Dockerfile --build-arg APP=owner .
#   docker build -f deploy/portal.Dockerfile --build-arg APP=admin .
#
# Built from the repository root because pnpm hoists dependencies to the
# workspace. Each portal uses Next.js standalone output (see next.config.ts), so
# the runtime image holds only `node server.js` and the files it traced.

# The same major version as .nvmrc, CI and the packages' "engines" (tracker
# NF-073). scripts/ci/check-node-version.mjs fails the build if they drift.
ARG NODE_VERSION=24

FROM node:${NODE_VERSION}-bookworm-slim AS build
ARG APP
RUN test -n "$APP" || (echo "Pass --build-arg APP=owner or APP=admin" && exit 1)
RUN npm install -g pnpm@11.1.3
WORKDIR /repo

# Manifests first, so a code-only change reuses the dependency layer.
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
COPY apps/${APP}/package.json apps/${APP}/package.json
COPY packages/types/package.json packages/types/package.json
RUN pnpm install --frozen-lockfile --filter "./apps/${APP}..."

COPY packages/types packages/types
COPY apps/${APP} apps/${APP}
ENV NEXT_TELEMETRY_DISABLED=1
RUN pnpm --filter "./apps/${APP}" build

# Standalone output leaves static assets and public/ for the host to copy.
RUN mkdir -p /out \
    && cp -r apps/${APP}/.next/standalone/. /out/ \
    && mkdir -p /out/apps/${APP}/.next \
    && cp -r apps/${APP}/.next/static /out/apps/${APP}/.next/static \
    && if [ -d apps/${APP}/public ]; then cp -r apps/${APP}/public /out/apps/${APP}/public; fi

FROM node:${NODE_VERSION}-bookworm-slim AS runtime
ARG APP
ENV NODE_ENV=production \
    NEXT_TELEMETRY_DISABLED=1 \
    HOSTNAME=0.0.0.0 \
    PORT=3000 \
    APP=${APP}
WORKDIR /app
COPY --from=build --chown=node:node /out /app
USER node
EXPOSE 3000
CMD ["sh", "-c", "exec node apps/${APP}/server.js"]
