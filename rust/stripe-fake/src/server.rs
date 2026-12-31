//! Finds and starts the server, once for each program of tests.

use std::env;
use std::io::{BufRead, BufReader};
use std::path::PathBuf;
use std::process::{Child, Command, Stdio};
use std::sync::OnceLock;

const MISSING: &str = "stripe-fake is not installed. Run `npm install --save-dev stripe-fake` or `composer require --dev jonobuilds/stripe-fake`, \
    or set STRIPE_FAKE_URL to a server that runs already.";

/// What the command is called: npm and Composer each write a script of their own for Windows, beside one that Windows cannot start.
const NAMES: &[&str] = if cfg!(windows) {
    &["stripe-fake.exe", "stripe-fake.cmd", "stripe-fake.bat"]
} else {
    &["stripe-fake"]
};

struct Running {
    url: String,
    /// Kept, because the server stops when the other end of its input closes: when the tests are over, however they end.
    _server: Option<Child>,
}

#[track_caller]
pub fn url() -> String {
    static RUNNING: OnceLock<Result<Running, String>> = OnceLock::new();
    match RUNNING.get_or_init(start) {
        Ok(running) => running.url.clone(),
        Err(why) => panic!("{why}"),
    }
}

fn start() -> Result<Running, String> {
    // An empty one is as good as none, which is how some CI systems write it.
    if let Some(url) = env::var("STRIPE_FAKE_URL")
        .ok()
        .filter(|url| !url.is_empty())
    {
        return Ok(Running {
            url: url.trim_end_matches('/').to_owned(),
            _server: None,
        });
    }

    let program = find().ok_or(MISSING)?;
    let mut server = Command::new(&program)
        .args(["--port=0", "--stop-with-stdin"])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .map_err(|error| format!("{} did not start: {error}", program.display()))?;

    let mut line = String::new();
    if let Some(output) = server.stdout.take() {
        BufReader::new(output)
            .read_line(&mut line)
            .map_err(|error| error.to_string())?;
    }
    let url = line
        .split_whitespace()
        .find(|word| word.starts_with("http://"))
        .ok_or_else(|| format!("{} did not start. It said: {line}", program.display()))?
        .to_owned();

    Ok(Running {
        url,
        _server: Some(server),
    })
}

fn find() -> Option<PathBuf> {
    // Cargo sets this to the folder of the package whose tests run.
    let folder = env::var_os("CARGO_MANIFEST_DIR")
        .map(PathBuf::from)
        .or_else(|| env::current_dir().ok())?;
    let nearby = folder.ancestors().flat_map(|folder| {
        ["node_modules/.bin", "vendor/bin"]
            .into_iter()
            .flat_map(move |place| NAMES.iter().map(move |name| folder.join(place).join(name)))
    });
    let path = env::var_os("PATH").unwrap_or_default();
    let installed: Vec<PathBuf> = env::split_paths(&path)
        .flat_map(|folder| NAMES.iter().map(move |name| folder.join(name)))
        .collect();

    nearby.chain(installed).find(|program| program.is_file())
}
