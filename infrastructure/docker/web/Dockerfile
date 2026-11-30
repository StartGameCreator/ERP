# Imagem de DESENVOLVIMENTO do front-end (Vite). O código vem por volume.
FROM node:24-bookworm-slim

ARG UID=1000
ARG GID=1000

RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates && rm -rf /var/lib/apt/lists/*
COPY entrypoint.sh /usr/local/bin/erp-web-entrypoint
RUN chmod 755 /usr/local/bin/erp-web-entrypoint \
 && mkdir -p /app/node_modules && chown -R ${UID}:${GID} /app

WORKDIR /app
ENTRYPOINT ["erp-web-entrypoint"]
