// Windows demonstration gateway. Does not start or publish an Internet tunnel.
import http from "node:http";
import net from "node:net";
import { spawn, execFileSync } from "node:child_process";
import { randomUUID } from "node:crypto";
import { existsSync, rmSync } from "node:fs";
import { setTimeout as wait } from "node:timers/promises";

const host = "127.0.0.1",
  port = 8900;
const origin = process.argv[2] || "http://127.0.0.1:8900";
const url = new URL(origin),
  tls = url.protocol === "https:";
if (url.origin !== origin || (!tls && origin !== "http://127.0.0.1:8900") || (url.port && tls))
  throw Error("Use an HTTPS origin without path or port.");
if (
  !existsSync("public/build/manifest.json") ||
  existsSync("public/hot") ||
  existsSync("bootstrap/cache/config.php")
)
  throw Error("Build assets, stop Vite and clear cached config first.");
const runId = randomUUID();
const workers = 15;
const env = {
  ...process.env,
  APP_CONFIG_CACHE: "bootstrap/cache/demo-" + runId + ".php",
  APP_ROUTES_CACHE: "bootstrap/cache/routes-" + runId + ".php",
  APP_DEBUG: "false",
  APP_URL: origin,
  COMOLATOR_TLS: tls ? "1" : "0",
  SESSION_SECURE_COOKIE: String(tls),
  REVERB_HOST: host,
  REVERB_PORT: "8910",
  REVERB_WORKERS: "5",
  REVERB_ALLOWED_ORIGINS: url.hostname,
};
const children = [];
let closing = false,
  next = 0;
function stop(code) {
  if (closing) return;
  closing = true;
  for (const child of children) child.kill();
  for (const path of [env.APP_CONFIG_CACHE, env.APP_ROUTES_CACHE]) rmSync(path, { force: true });
  process.exit(code);
}
if (process.send) {
  process.on("disconnect", () => stop(0));
  process.on("message", (m) => {
    if (m === "stop") stop(0);
  });
}
process.on("SIGINT", () => stop(0));
process.on("SIGTERM", () => stop(0));
function run(...args) {
  const child = spawn("php", args, { env, windowsHide: true, stdio: "ignore" });
  children.push(child);
  child.once("exit", () => {
    if (!closing) {
      console.error("A PHP service stopped. Check local ports and Laravel logs.");
      stop(1);
    }
  });
  child.once("error", () => stop(1));
}
const gateway = http.createServer((req, res) => {
  if (
    req.headers.host !== url.host ||
    !req.url.startsWith("/") ||
    req.url.startsWith("//") ||
    /^\/(?:apps?|ws)(?:\/|$)/.test(req.url)
  ) {
    res.writeHead(404).end();
    return;
  }
  const headers = { ...req.headers, host: url.host, connection: "close" };
  for (const name of Object.keys(headers))
    if (
      name.startsWith("x-forwarded-") ||
      ["forwarded", "upgrade", "proxy-authorization"].includes(name)
    )
      delete headers[name];
  const upstream = http.request(
    { host, port: 8920 + (next++ % workers), method: req.method, path: req.url, headers },
    (r) => {
      res.writeHead(r.statusCode, r.headers);
      r.pipe(res);
    },
  );
  upstream.on("error", () => {
    if (!res.headersSent) res.writeHead(502);
    res.end();
  });
  req.pipe(upstream);
});
gateway.on("upgrade", (req, socket, head) => {
  const match = req.url.match(/^\/(?:ws\/([1-4])\/)?app\/[a-zA-Z0-9_-]+(?:\?.*)?$/);
  if (
    !match ||
    req.headers.host !== url.host ||
    req.headers.origin !== origin ||
    req.headers.upgrade?.toLowerCase() !== "websocket" ||
    req.method !== "GET"
  )
    return socket.destroy();
  const target = net.connect(8910 + Number(match[1] || 0), host, () => {
    const path = req.url.replace(/^\/ws\/[1-4]\//, "/");
    target.write(
      "GET " +
        path +
        " HTTP/1.1\r\nHost: " +
        url.host +
        "\r\nOrigin: " +
        origin +
        "\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: " +
        req.headers["sec-websocket-key"] +
        "\r\n\r\n",
    );
    if (head.length) target.write(head);
    socket.pipe(target).pipe(socket);
  });
  for (const stream of [socket, target]) {
    stream.on("error", () => stream.destroy());
    stream.on("close", () => {
      target.destroy();
      socket.destroy();
    });
  }
});
function probe(port) {
  return new Promise((ok, fail) => {
    const s = net.createServer();
    s.once("error", fail);
    s.listen(port, host, () => s.close(ok));
  });
}
try {
  await Promise.all(
    [
      8900,
      8910,
      8911,
      8912,
      8913,
      8914,
      ...Array.from({ length: workers }, (_, i) => 8920 + i),
    ].map(probe),
  );
  const cli = (...args) => execFileSync("php", args, { env, stdio: "inherit" });
  cli("artisan", "migrate", "--no-interaction");
  cli("scripts/checks/e01-environment.php");
  cli("artisan", "config:cache");
  cli("artisan", "route:cache");
  for (let i = 0; i < 5; i++) {
    run("artisan", "reverb:start", "--host=" + host, "--port=" + (8910 + i));
  }
  for (let i = 0; i < workers; i++) {
    run(
      "-d",
      "zend_extension=opcache",
      "-d",
      "opcache.enable_cli=1",
      "-d",
      "opcache.validate_timestamps=0",
      "-S",
      host + ":" + (8920 + i),
      "-t",
      "public",
      "scripts/dev/router.php",
    );
  }
  await wait(1800);
  for (let i = 0; i < workers; i++) {
    const r = await fetch("http://" + host + ":" + (8920 + i) + "/up", {
      signal: AbortSignal.timeout(5000),
    });
    if (!r.ok) throw Error("HTTP health check failed");
    if (i >= 5) continue;
    await new Promise((ok, fail) => {
      const s = net.connect(8910 + i, host, () => {
        s.destroy();
        ok();
      });
      s.on("error", fail);
    });
  }
  run("artisan", "schedule:work");
  run("artisan", "queue:work", "--sleep=2", "--tries=3");
  gateway.on("error", () => stop(1));
  gateway.listen(port, host, () => console.log("Ready. " + origin + "   Ctrl+C to stop."));
} catch (error) {
  console.error(error.message);
  stop(1);
}
