# curl with HTTP/3 (ngtcp2 on OpenSSL 3.5 QUIC TLS + nghttp3) for the tls-h3 e2e
# case and HTTP/3 benchmarks:
#   docker build -t pam-curl-h3:local -f tests/e2e/docker/curl-h3.Dockerfile tests/e2e/docker
#   docker run --rm --network host pam-curl-h3:local --http3-only -k https://127.0.0.1:PORT/
FROM alpine:edge
RUN apk add --no-cache nghttp2-libs openssl zlib libpsl c-ares libidn2 \
 && apk add --no-cache --virtual .build build-base openssl-dev nghttp2-dev zlib-dev curl perl pkgconf linux-headers \
 && cd /tmp \
 && curl -fsSL https://github.com/ngtcp2/nghttp3/releases/download/v1.19.0/nghttp3-1.19.0.tar.xz -o nghttp3.tar.xz \
 && echo "228e17f5cc3d4de7bfced9912bd09de30e7f45741cc47503cf88d3fa9209e155  nghttp3.tar.xz" | sha256sum -c - \
 && curl -fsSL https://github.com/ngtcp2/ngtcp2/releases/download/v1.26.0/ngtcp2-1.26.0.tar.xz -o ngtcp2.tar.xz \
 && echo "7804aa0fa1c39942ba322a90805824c37231f7675b08d0c3cc4332858a7b085e  ngtcp2.tar.xz" | sha256sum -c - \
 && tar xf nghttp3.tar.xz && cd nghttp3-1.19.0 && ./configure --prefix=/opt/h3 --enable-lib-only >/dev/null && make -j4 >/dev/null && make install >/dev/null \
 && cd /tmp && tar xf ngtcp2.tar.xz && cd ngtcp2-1.26.0 && PKG_CONFIG_PATH=/opt/h3/lib/pkgconfig ./configure --prefix=/opt/h3 --enable-lib-only --with-openssl >/dev/null && make -j4 >/dev/null && make install >/dev/null \
 && curl -fsSL https://curl.se/download/curl-8.23.0.tar.xz -o /tmp/curl.tar.xz \
 && cd /tmp && tar xf curl.tar.xz && cd curl-8.23.0 \
 && PKG_CONFIG_PATH=/opt/h3/lib/pkgconfig LDFLAGS=-Wl,-rpath,/opt/h3/lib ./configure --prefix=/opt/curl --with-openssl --with-ngtcp2 --with-nghttp3 --with-nghttp2 --disable-ldap --without-libpsl --disable-manual >/dev/null \
 && make -j4 >/dev/null && make install >/dev/null \
 && cd / && rm -rf /tmp/* && apk del .build && /opt/curl/bin/curl --version
ENTRYPOINT ["/opt/curl/bin/curl"]
