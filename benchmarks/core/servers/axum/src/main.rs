//! axum on hyper/Tokio: `core-axum <port> <workers> <static dir>`.
//! GET /plaintext answers 13 bytes; GET /static/<file> is tower-http's ServeDir.
//! Connections get TCP_NODELAY, as in every other server here (axum::serve
//! leaves it off, and Nagle then holds the body behind the headers).

use axum::{http::header, routing::get, serve::ListenerExt, Router};
use tower_http::services::ServeDir;

fn main() {
    let args: Vec<String> = std::env::args().collect();
    assert!(
        args.len() == 4,
        "usage: core-axum <port> <workers> <static dir>"
    );
    let port: u16 = args[1].parse().expect("port");
    let workers: usize = args[2].parse().expect("workers");
    let dir = args[3].clone();

    tokio::runtime::Builder::new_multi_thread()
        .worker_threads(workers)
        .enable_all()
        .build()
        .expect("runtime")
        .block_on(async move {
            let app = Router::new()
                .route(
                    "/plaintext",
                    get(|| async { ([(header::CONTENT_TYPE, "text/plain")], "Hello, World!") }),
                )
                .nest_service("/static", ServeDir::new(dir));
            let listener = tokio::net::TcpListener::bind(("127.0.0.1", port))
                .await
                .expect("bind")
                .tap_io(|tcp| {
                    if let Err(err) = tcp.set_nodelay(true) {
                        eprintln!("TCP_NODELAY: {err}");
                    }
                });
            axum::serve(listener, app).await.expect("serve");
        });
}
