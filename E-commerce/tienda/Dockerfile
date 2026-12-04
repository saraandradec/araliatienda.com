FROM node:24-alpine

WORKDIR /app

COPY package.json *.mjs *.js *.css ./
COPY assets ./assets
COPY fonts ./fonts

RUN mkdir -p /data/uploads && chown -R node:node /app /data

USER node

ENV PORT=4177 \
    HOST=0.0.0.0 \
    ARALIA_DATA_DIR=/data

EXPOSE 4177

VOLUME ["/data"]

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
  CMD wget -qO- http://127.0.0.1:4177/salud || exit 1

CMD ["node", "server.mjs"]
