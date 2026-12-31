//! may-minihttp: `core-may-minihttp <port> <workers> <static dir>`.
//! GET /plaintext answers 13 bytes. The crate has no file server, so
//! GET /static/16k.bin reads the file on every request, as a file server does
//! without a cache of its own.

use std::io;
use std::path::PathBuf;
use std::sync::Arc;

use may_minihttp::{HttpServer, HttpService, Request, Response};

#[derive(Clone)]
struct Bench {
    file: Arc<PathBuf>,
}

impl HttpService for Bench {
    fn call(&mut self, req: Request, res: &mut Response) -> io::Result<()> {
        match req.path() {
            "/plaintext" => {
                res.header("Content-Type: text/plain");
                res.body("Hello, World!");
            }
            "/static/16k.bin" => {
                res.header("Content-Type: application/octet-stream");
                res.body_vec(std::fs::read(self.file.as_path())?);
            }
            _ => {
                res.status_code(404, "Not Found");
            }
        }
        Ok(())
    }
}

fn main() {
    let args: Vec<String> = std::env::args().collect();
    assert!(
        args.len() == 4,
        "usage: core-may-minihttp <port> <workers> <static dir>"
    );
    let port: u16 = args[1].parse().expect("port");
    let workers: usize = args[2].parse().expect("workers");
    may::config().set_workers(workers);
    let file = Arc::new(PathBuf::from(&args[3]).join("16k.bin"));
    let server = HttpServer(Bench { file })
        .start(("127.0.0.1", port))
        .expect("bind");
    server.join().expect("server");
}
