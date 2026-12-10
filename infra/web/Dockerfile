# syntax=docker/dockerfile:1
# twes-in web: the Angular bundle built once, then served by nginx, which also proxies /api to the API container.
# Node is named once here (scripts/gates/version-pins.sh reads this line); both stages that run it start from it.
FROM node:26.13.1-alpine AS node-base

FROM node-base AS build
WORKDIR /app
COPY web/package.json web/package-lock.json ./
# Behind a proxy that re-terminates TLS (a cloud session), npm is handed its CA as the optional secret extra_ca
# (compose.extra-ca.yaml) through NODE_EXTRA_CA_CERTS, for this step only; without it the step runs as it always did.
RUN --mount=type=secret,id=extra_ca \
    if [ -s /run/secrets/extra_ca ]; then export NODE_EXTRA_CA_CERTS=/run/secrets/extra_ca; fi \
 && npm ci --strict-allow-scripts --no-audit --no-fund
COPY web/ ./
# The TypeScript types under src/app/api are generated, gitignored and kept out of the build context
# (.dockerignore): they come from the api image's exported OpenAPI document, so the bundle always matches the
# API it is built with. `api` is the additional build context compose.yaml points at the api service.
# `api` is not a stage of this file: it is the additional build context compose.yaml binds to the api service.
# hadolint ignore=DL3022
COPY --from=api /app/var/openapi.json /openapi.json
# The build this bundle is (scripts/build-version.sh, passed by the Makefile and CI), served as /version.json: a page
# reads it when it starts and again later, and a new one means a new build is out (shared/build/build-info.ts).
ARG BUILD_VERSION=""
ARG BUILD_COMMIT=""
RUN printf '{"version":"%s","commit":"%s"}\n' "$BUILD_VERSION" "$BUILD_COMMIT" > public/version.json \
 && OPENAPI_JSON=/openapi.json npm run api:types \
 && npm run build -- --configuration production

# Live development (compose.live.yaml, `make up`): the Angular dev server over web/ mounted from the host, so an edit
# shows without a rebuild. Its node_modules and build cache are volumes of their own, installed here for this image's
# libc, never the host's; both belong to the image's `node` user, uid 1000, which also owns what it writes into the mounted source.
FROM node-base AS live
WORKDIR /app
RUN mkdir -p node_modules .angular && chown 1000:1000 /app node_modules .angular
COPY --chmod=755 infra/web/live.sh /usr/local/bin/web-live
USER 1000:1000
CMD ["web-live"]
# The first start installs the dependencies before it serves: minutes, not seconds.
HEALTHCHECK --interval=5s --timeout=3s --start-period=600s --retries=5 \
  CMD wget -q -O /dev/null http://127.0.0.1/ || exit 1

# The slim variant: the same nginx binary, built with the same modules (sub_filter for the CSP nonce, gzip, realip), less
# the dynamic modules this configuration never loads (image_filter, xslt, geoip, njs, acme) and the libraries only they
# pull in (freetype, fontconfig, libxpm, expat, brotli, curl), which carried every finding the full image had.
FROM nginx:1.31.11-alpine-slim
COPY infra/web/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist/web/browser /usr/share/nginx/html
HEALTHCHECK --interval=5s --timeout=3s --start-period=5s --retries=5 \
  CMD wget -q -O /dev/null http://127.0.0.1/ || exit 1
