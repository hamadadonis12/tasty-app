# TastyLife Push Notification Service.
#
#   docker build -f deploy/push.Dockerfile .
#
# Reads push.notifications from Kafka and sends through Firebase (iPhone,
# Android) and Huawei Push Kit. Built from the repository root because it is
# a member of the pnpm workspace.

ARG NODE_VERSION=24

FROM node:${NODE_VERSION}-bookworm-slim AS build
RUN npm install -g pnpm@11.1.3
WORKDIR /repo

COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
COPY apps/push-notifications/package.json apps/push-notifications/package.json
RUN pnpm install --frozen-lockfile --filter "./apps/push-notifications..."

COPY apps/push-notifications apps/push-notifications
RUN pnpm --filter ./apps/push-notifications build \
    && pnpm --filter ./apps/push-notifications deploy --prod --legacy /out

FROM node:${NODE_VERSION}-bookworm-slim AS runtime
ENV NODE_ENV=production \
    HEALTH_PORT=8090
WORKDIR /app
COPY --from=build --chown=node:node /out /app
USER node
EXPOSE 8090
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD node -e "fetch('http://127.0.0.1:'+process.env.HEALTH_PORT+'/health').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"
CMD ["node", "dist/main.js"]
