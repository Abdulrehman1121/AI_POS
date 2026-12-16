FROM node:22-bookworm-slim AS build
WORKDIR /app
COPY apps/frontend/package*.json ./
RUN --mount=type=secret,id=proxy_ca \
    if [ -f /run/secrets/proxy_ca ]; then export NODE_EXTRA_CA_CERTS=/run/secrets/proxy_ca; fi; \
    npm ci
COPY apps/frontend/ ./
RUN npm run build
FROM nginx:stable-alpine
COPY --from=build --chown=nginx:nginx /app/dist /usr/share/nginx/html
COPY infrastructure/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY infrastructure/nginx/locations.conf /etc/nginx/trifold-locations.conf
