# Base images by digest and PHP by exact package version, so a build is
# reproducible and the PHP patch level in production is known (audit B11).
# Bump all three together; packages.sury.org keeps only the latest build, so a
# stale pin fails the build instead of silently installing something else.
# Tag of each digest: debian:bookworm-slim.
ARG PHP_EMBED_VERSION=8.5.13-3+debsuryorg12.1+1

FROM debian:bookworm-slim@sha256:734a72b3d6142a71993b4bc580ca01d8ca687f77a2c422d96a961d3376b179bc AS build
ARG PHP_EMBED_VERSION

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl gnupg build-essential \
        patchelf pkg-config libssl-dev libbrotli-dev zlib1g-dev \
    && curl -fsSL https://packages.sury.org/php/apt.gpg \
        | gpg --dearmor -o /usr/share/keyrings/php-sury.gpg \
    && echo "deb [signed-by=/usr/share/keyrings/php-sury.gpg] https://packages.sury.org/php/ bookworm main" \
        > /etc/apt/sources.list.d/php-sury.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        "php8.5-dev=${PHP_EMBED_VERSION}" "libphp8.5-embed=${PHP_EMBED_VERSION}" \
    && rm -rf /var/lib/apt/lists/*

# The C core and its PHP tooling, installed as a self-contained layout:
# /opt/pam/{bin/pam, lib/ (libphp and its dependencies), etc/, share/pam/}.
WORKDIR /source
COPY c ./c
COPY native ./native
COPY runtime ./runtime
COPY scripts/build-php-bundle.sh scripts/build-c.sh ./scripts/
COPY install.sh ./
RUN scripts/build-c.sh \
    && mkdir -p /opt/pam/bin /opt/pam/share/pam/cli /opt/pam/share/pam/runtime \
    && cp c/build/bin/pam /opt/pam/bin/pam \
    && strip --strip-debug /opt/pam/bin/pam \
    && cp -RL c/build/lib c/build/etc /opt/pam/ \
    && for part in bin src schemas templates; do \
        cp -RL "c/build/share/pam/cli/${part}" "/opt/pam/share/pam/cli/${part}"; done \
    && cp -RL c/build/share/pam/cli-text /opt/pam/share/pam/cli-text \
    && touch /opt/pam/share/pam/cli-text/* \
    && cp -L c/build/share/pam/install.sh c/build/share/pam/update-authority.json /opt/pam/share/pam/ \
    && cp runtime/*.php runtime/catalog.json runtime/ios-runtimes.json /opt/pam/share/pam/runtime/ \
    && patchelf --set-rpath '$ORIGIN/../lib' /opt/pam/bin/pam \
    && /opt/pam/bin/pam --version

FROM debian:bookworm-slim@sha256:734a72b3d6142a71993b4bc580ca01d8ca687f77a2c422d96a961d3376b179bc AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates tini \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 10001 --shell /usr/sbin/nologin pam

COPY --from=build /opt/pam /opt/pam
# The C core finds its layout from its own path, through the link.
RUN ln -s /opt/pam/bin/pam /usr/local/bin/pam && pam --version
WORKDIR /app
USER 10001:10001
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/pam"]
CMD ["--help"]
