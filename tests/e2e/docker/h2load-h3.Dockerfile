# h2load with HTTP/3 (nghttp2 1.69 apps on ngtcp2 + nghttp3, OpenSSL 3.5 QUIC
# TLS) for the HTTP/3 benchmarks; Alpine's h2load is built without QUIC.
#   docker build -t pam-h2load-h3:local -f tests/e2e/docker/h2load-h3.Dockerfile tests/e2e/docker
#   docker run --rm --network host pam-h2load-h3:local --h3 -n 10000 -c 16 https://127.0.0.1:PORT/
FROM alpine:edge
RUN apk add --no-cache openssl zlib libev c-ares libstdc++ \
 && apk add --no-cache --virtual .build build-base openssl-dev zlib-dev libev-dev c-ares-dev curl pkgconf linux-headers \
 && cd /tmp \
 && curl -fsSL https://github.com/ngtcp2/nghttp3/releases/download/v1.19.0/nghttp3-1.19.0.tar.xz -o nghttp3.tar.xz \
 && echo "228e17f5cc3d4de7bfced9912bd09de30e7f45741cc47503cf88d3fa9209e155  nghttp3.tar.xz" | sha256sum -c - \
 && curl -fsSL https://github.com/ngtcp2/ngtcp2/releases/download/v1.26.0/ngtcp2-1.26.0.tar.xz -o ngtcp2.tar.xz \
 && echo "7804aa0fa1c39942ba322a90805824c37231f7675b08d0c3cc4332858a7b085e  ngtcp2.tar.xz" | sha256sum -c - \
 && curl -fsSL https://github.com/nghttp2/nghttp2/releases/download/v1.69.0/nghttp2-1.69.0.tar.xz -o nghttp2.tar.xz \
 && echo "1fb324b6ec2c56f6bde0658f4139ffd8209fa9e77ce98fd7a5f63af8d0e508ad  nghttp2.tar.xz" | sha256sum -c - \
 && tar xf nghttp3.tar.xz && cd nghttp3-1.19.0 && ./configure --prefix=/opt/h3 --enable-lib-only >/dev/null && make -j4 >/dev/null && make install >/dev/null \
 && cd /tmp && tar xf ngtcp2.tar.xz && cd ngtcp2-1.26.0 && PKG_CONFIG_PATH=/opt/h3/lib/pkgconfig ./configure --prefix=/opt/h3 --enable-lib-only --with-openssl >/dev/null && make -j4 >/dev/null && make install >/dev/null \
 && cd /tmp && tar xf nghttp2.tar.xz && cd nghttp2-1.69.0 \
 && PKG_CONFIG_PATH=/opt/h3/lib/pkgconfig LDFLAGS=-Wl,-rpath,/opt/h3/lib ./configure --prefix=/opt/h3 --enable-app --enable-http3 --disable-python-bindings --disable-examples --disable-hpack-tools >/dev/null \
 && make -j4 >/dev/null && make install >/dev/null \
 && cd / && rm -rf /tmp/* && apk del .build && /opt/h3/bin/h2load --version
ENTRYPOINT ["/opt/h3/bin/h2load"]
