//! Just enough HTTP for a server on this computer, so that the crate needs no HTTP library or async runtime.

use std::io::{Error, ErrorKind, Read, Result, Write};
use std::net::TcpStream;

use serde_json::Value;

pub fn send(
    url: &str,
    method: &str,
    path: &str,
    key: &str,
    kind: &str,
    body: &str,
) -> Result<Value> {
    let host = url
        .strip_prefix("http://")
        .unwrap_or(url)
        .trim_end_matches('/');
    let mut stream = TcpStream::connect(host)?;
    // It waits as long as it takes, because the server answers only once your application has answered every webhook.
    stream.write_all(
        format!(
            "{method} {path} HTTP/1.1\r\nHost: {host}\r\nAuthorization: Bearer {key}\r\nContent-Type: {kind}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
            body.len()
        )
        .as_bytes(),
    )?;

    // The server closes the connection after its answer.
    let mut answer = String::new();
    stream.read_to_string(&mut answer)?;
    let (_, body) = answer
        .split_once("\r\n\r\n")
        .ok_or_else(|| Error::new(ErrorKind::UnexpectedEof, "the connection broke"))?;

    serde_json::from_str(body).map_err(|error| Error::new(ErrorKind::InvalidData, error))
}

pub fn encode(text: &str) -> String {
    text.bytes()
        .map(|byte| match byte {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' => {
                char::from(byte).to_string()
            }
            _ => format!("%{byte:02X}"),
        })
        .collect()
}
