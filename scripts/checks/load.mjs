// Run from the repository root with project PHP on PATH. Only loopback endpoints.
import { spawn, execFileSync } from "node:child_process";
import { randomBytes, randomUUID } from "node:crypto";
import { mkdirSync, writeFileSync, rmSync } from "node:fs";
import { resolve } from "node:path";
import { setTimeout as wait } from "node:timers/promises";
import os from "node:os";
import assert from "node:assert/strict";
import WebSocket from "ws";

mkdirSync(".cache", { recursive: true });
const tag = "load-" + randomBytes(8).toString("hex");
const env = {
  ...process.env,
  APP_ENV: "load",
  APP_DEBUG: "false",
  APP_KEY: "base64:" + randomBytes(32).toString("base64"),
  APP_CONFIG_CACHE: ".cache/" + tag + ".php",
  APP_ROUTES_CACHE: ".cache/" + tag + "-routes.php",
  DB_CONNECTION: "sqlite",
  DB_DATABASE: resolve(".cache", tag + ".sqlite"),
  DB_URL: "",
  SESSION_COOKIE: tag.replace("-", ""),
  SESSION_SECURE_COOKIE: "false",
  BCRYPT_ROUNDS: "4",
  REVERB_HOST: "127.0.0.1",
  REVERB_PORT: "8860",
  REVERB_WORKERS: "5",
  REVERB_APP_KEY: tag,
  REVERB_APP_SECRET: randomUUID(),
  REVERB_ALLOWED_ORIGINS: "127.0.0.1",
};
const php = (...args) => {
  try {
    return execFileSync("php", args, { env, encoding: "utf8" });
  } catch {
    throw Error("PHP failed: " + args[0] + " " + (args[1] || ""));
  }
};
const children = [],
  sockets = [],
  events = [],
  drafts = [],
  updates = [];
let stopped = false,
  failure;
function serve(...args) {
  const p = spawn("php", args, { env, windowsHide: true, stdio: "ignore" });
  children.push(p);
  p.on("exit", (code) => {
    if (!stopped) failure = Error("Worker exit " + code);
  });
}
const check = () => {
  if (failure) throw failure;
};
const stats = (a) => {
  a.sort((x, y) => x - y);
  return {
    count: a.length,
    p95: Math.ceil(a[Math.ceil(a.length * 0.95) - 1]),
    max: Math.ceil(a.at(-1)),
  };
};
const count = process.argv.includes("--smoke") ? 3 : 100;
const clock = () => performance.now();
function client(room, index) {
  const cookies = new Map(),
    seen = new Map();
  const path = index ? room.path : "/classrooms/" + room.id;
  async function request(url, body) {
    check();
    const worker = room.workers[room.cursor++ % room.workers.length];
    const response = await fetch(worker + url, {
      method: body ? "POST" : "GET",
      redirect: "manual",
      signal: AbortSignal.timeout(20000),
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        Cookie: [...cookies].map(([k, v]) => k + "=" + v).join("; "),
        "X-XSRF-TOKEN": decodeURIComponent(cookies.get("XSRF-TOKEN") || ""),
      },
      body: body && JSON.stringify(body),
    });
    for (const item of response.headers.getSetCookie()) {
      const pair = item.split(";")[0],
        i = pair.indexOf("=");
      cookies.set(pair.slice(0, i), pair.slice(i + 1));
    }
    if (![200, 302, 204].includes(response.status))
      throw Error(
        "HTTP " +
          response.status +
          " " +
          (url === room.path ? "join" : url.split("/").pop()) +
          " " +
          (body?.action || ""),
      );
    const text = await response.text();
    return response.headers.get("content-type")?.includes("application/json") && text
      ? JSON.parse(text)
      : null;
  }
  const api = (suffix = "", body) =>
    request(path + "/attendance" + (index && !suffix && !body ? "/state" : suffix), body);
  async function connect() {
    await request(index ? path : "/login");
    await request(
      index ? path : "/login",
      index
        ? { name: "Student " + index, group: "G" }
        : { email: room.email, password: room.password },
    );
    const channel = "private-room." + room.id;
    const ws = new WebSocket(
      "ws://127.0.0.1:" + room.live.port + "/app/" + tag + "?protocol=7&client=js&version=8.4.0",
      { origin: room.url },
    );
    sockets.push(ws);
    await new Promise((ok, fail) => {
      const timer = setTimeout(() => fail(Error("Subscription timeout")), 15000);
      function error(e) {
        clearTimeout(timer);
        failure = e;
        fail(e);
      }
      ws.on("error", error);
      ws.on("close", () => {
        if (!stopped) error(Error("WebSocket closed"));
      });
      ws.on("message", async (raw) => {
        try {
          const { event, data } = JSON.parse(raw);
          const send = (event, data) => ws.send(JSON.stringify({ event, data }));
          if (event === "pusher:ping") return send("pusher:pong", {});
          if (event === "pusher:connection_established") {
            const { auth } = await api("/subscribe", {
              channel_name: channel,
              socket_id: JSON.parse(data).socket_id,
            });
            send("pusher:subscribe", { channel, auth });
          } else if (event === "pusher_internal:subscription_succeeded") {
            clearTimeout(timer);
            ok();
          } else if (event === "room.changed") seen.set(JSON.parse(data).version, clock());
          else if (event === "pusher:error") error(Error("Reverb " + JSON.stringify(data)));
        } catch (e) {
          error(e);
        }
      });
    });
  }
  return { api, connect, seen, report: (id) => request(path + "/reviews/" + id) };
}
async function batch(items, size, work) {
  for (let i = 0; i < items.length; i += size)
    await Promise.all(items.slice(i, i + size).map(work));
}
async function measure(room, actor, suffix, payload, answer) {
  const start = clock();
  if (answer) await wait(350);
  const sent = clock();
  const state = await actor.api(suffix, payload);
  const peers = room.all.filter((p) => p !== actor);
  while (peers.some((p) => !p.seen.has(state.version))) {
    check();
    if (clock() - sent > 10000) throw Error("Missing notification");
    await wait(2);
  }
  for (const p of peers) events.push(p.seen.get(state.version) - sent);
  if (process.argv.includes("--broadcast")) {
    await Promise.all(
      peers.map(async (peer) => {
        const current = await peer.api();
        assert.equal(current.quick.active.id, state.quick.active.id);
        updates.push(clock() - sent);
      }),
    );
    return state;
  }
  const observer = actor === room.teacher ? room.students[0] : room.teacher;
  const snapshot = await observer.api();
  assert(snapshot.version >= state.version);
  updates.push(clock() - sent);
  if (answer) {
    const report = await observer.report(room.run);
    assert(report.students.some((s) => s.answers[0]?.value === answer));
    drafts.push(clock() - start);
  }
  return state;
}
try {
  writeFileSync(env.DB_DATABASE, "", { flag: "wx" });
  php("artisan", "migrate", "--force", "--quiet");
  php("artisan", "config:cache");
  php("artisan", "route:cache");
  const rooms = JSON.parse(php("scripts/checks/load-fixture.php"));
  for (let i = 0; i < 5; i++)
    serve("artisan", "reverb:start", "--host=127.0.0.1", "--port=" + (8860 + i));
  for (const room of rooms) {
    const host = "127.0.0.1:" + (8870 + room.id);
    room.workers = [];
    room.cursor = 0;
    for (let i = 0; i < 3; i++) {
      const address = "127.0.0.1:" + (8870 + room.id + i * 5);
      serve(
        "-d",
        "zend_extension=opcache",
        "-d",
        "opcache.enable_cli=1",
        "-d",
        "opcache.validate_timestamps=0",
        "-S",
        address,
        "-t",
        "public",
      );
      room.workers.push("http://" + address);
    }
    room.url = "http://" + host;
    room.teacher = client(room, 0);
    room.students = Array.from({ length: count }, (_, i) => client(room, i + 1));
    room.all = [room.teacher, ...room.students];
  }
  await wait(1500);
  await Promise.all(rooms.map((r) => batch(r.all, 2, (c) => c.connect())));
  console.log(sockets.length, "subscribed");
  await Promise.all(
    rooms.map(async (r) => {
      const launch = await measure(r, r.teacher, "/tests", {
        action: "launch",
        previous: 0,
        quick: true,
        type: "text",
        text: "Пример класса?",
      });
      if (process.argv.includes("--broadcast")) return;
      r.run = launch.quick.active.id;
      await measure(r, r.teacher, "/queue", { action: "toggle", open: true, epoch: 0 });
      for (const [i, s] of r.students.entries()) {
        await measure(r, s, "/tests", { action: "start", quick: true, run: r.run });
        await measure(r, s, "/queue", {
          action: "join",
          reason: r.reason,
          reasonRevision: 0,
          revision: 0,
          epoch: 1,
        });
        const answer = "Draft " + i;
        await measure(
          r,
          s,
          "/tests",
          {
            action: "answer",
            quick: true,
            run: r.run,
            version: 0,
            position: 1,
            revision: 0,
            mutation: randomUUID(),
            answer,
          },
          answer,
        );
      }
      await measure(r, r.teacher, "/tests", {
        action: "close",
        quick: true,
        run: r.run,
        confirmed: true,
      });
      const final = await r.teacher.report(r.run);
      assert.equal(new Set(final.students.map((s) => s.answers[0]?.value)).size, count);
      assert.equal(
        final.students.filter((s) => s.answers[0]?.value?.startsWith("Draft ")).length,
        count,
      );
      assert.equal((await r.teacher.api()).queue.waiting.length, count);
    }),
  );
  check();
  const result = {
    system: [
      os.platform(),
      os.release(),
      os.cpus()[0].model,
      os.cpus().length,
      os.totalmem(),
      process.version,
      php("-r", "echo PHP_VERSION;"),
    ],
    network: "loopback",
    rooms: rooms.length,
    studentsPerRoom: count,
    connections: sockets.length,
    errors: 0,
    notificationsMs: stats(events),
    observerSnapshotMs: stats(updates),
    draftToReportMs: drafts.length ? stats(drafts) : null,
  };
  console.log(result);
  writeFileSync(
    ".cache/" +
      (process.argv.includes("--broadcast") ? "broadcast" : count === 100 ? "load" : "smoke") +
      ".json",
    JSON.stringify(result, null, 2),
  );
  if (result.observerSnapshotMs.p95 > 2000 || result.draftToReportMs?.max > 2000)
    process.exitCode = 2;
} finally {
  stopped = true;
  for (const ws of sockets) ws.terminate();
  for (const p of children) p.kill();
  for (const path of [env.APP_ROUTES_CACHE, env.APP_CONFIG_CACHE]) rmSync(path, { force: true });
}
