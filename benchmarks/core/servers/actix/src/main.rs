//! actix-web: `core-actix <port> <workers> <static dir>`.
//! GET /plaintext answers 13 bytes; GET /static/<file> is actix-files.

use actix_web::{http::header::ContentType, web, App, HttpResponse, HttpServer};

async fn plaintext() -> HttpResponse {
    HttpResponse::Ok()
        .content_type(ContentType::plaintext())
        .body("Hello, World!")
}

#[actix_web::main]
async fn main() -> std::io::Result<()> {
    let args: Vec<String> = std::env::args().collect();
    assert!(
        args.len() == 4,
        "usage: core-actix <port> <workers> <static dir>"
    );
    let port: u16 = args[1].parse().expect("port");
    let workers: usize = args[2].parse().expect("workers");
    let dir = args[3].clone();

    HttpServer::new(move || {
        App::new()
            .route("/plaintext", web::get().to(plaintext))
            .service(actix_files::Files::new("/static", dir.clone()))
    })
    .workers(workers)
    .bind(("127.0.0.1", port))?
    .run()
    .await
}
