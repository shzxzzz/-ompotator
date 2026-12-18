import { computed, onMounted, onUnmounted, ref } from "vue";

import Echo from "laravel-echo";
import Pusher from "pusher-js";

export type LiveConfig = { key: string; port: number; worker?: number; channel: string };
type Mark = { present: boolean; revision: number; time: string | null };
export type AttendanceRow = Mark & {
  id: number;
  target: "seat" | "person";
  participant: number | null;
  name: string;
  group: string;
  duplicate: boolean;
  extra: boolean;
  recent: boolean;
};
export type Reason = { id: number; label: string; revision: number };
type Entry = { id: number; reason: string; state: "called" | "waiting" };
type Person = Entry & { name: string; group: string };
export type RoomQueue = {
  open: boolean;
  epoch: number;
  reasons: Reason[];
  waiting?: Person[];
  called?: Person | null;
  version?: number;
  mine?: (Entry & { position: number }) | null;
  revision?: number;
  notice?: "finished" | "skipped" | null;
};
export type Answer = number | number[] | string | null;
export type Task = {
  position: number;
  version: number;
  revision: number;
  deadline: number | null;
  text: string;
  type: "single" | "multiple" | "boolean" | "text" | "numeric";
  options: string[] | null;
  answer: Answer;
  answered: number;
};
export type Result = {
  points: string;
  percent: string;
  progress: string;
  answers: { position: number; text: string; value: string; score: string }[];
};
export type Run = {
  guided: boolean;
  step?: number;
  accepting?: boolean;
  prompts?: string[];
  published: boolean;
  result?: Result;
  id: number;
  title: string;
  minutes: number | null;
  noReturn: boolean;
  total: number;
  phase?: "running" | "ready" | "submitted" | "timeout" | "closed" | "missed";
  task?: Task;
  started?: number;
  finished?: number;
};
export type RoomTests = {
  now: number;
  closed: boolean;
  templates?: { id: number; title: string; mode: string }[];
  active: Run | null;
  history: Run[];
};
export type TestSender = (
  data: Record<string, unknown>,
) => Promise<"ok" | "conflict" | "invalid" | "offline">;
type Snapshot = {
  quick: RoomTests;
  tests: RoomTests | null;
  queue: RoomQueue | null;
  version: number;
  epoch: number;
  open: boolean;
  closed: boolean;
  mine?: Mark;
  rows?: AttendanceRow[];
  pending?: { id: number; participant_id: number }[];
};

function xsrf() {
  return decodeURIComponent(
    document.cookie
      .split("; ")
      .find((s) => s.startsWith("XSRF-TOKEN="))
      ?.slice(11) ?? "",
  );
}

export function useAttendance(config: LiveConfig, ended = false, navigating = () => false) {
  const path = location.pathname.replace(/\/$/, "") + "/attendance";
  const state = ref<Snapshot>(),
    saving = ref(false),
    testError = ref(""),
    quickError = ref(""),
    queueBusy = ref(false),
    queueError = ref(""),
    problem = ref(""),
    online = ref(navigator.onLine),
    live = ref(false);
  const connection = computed(() =>
    !online.value
      ? "Нет связи. Повторяем подключение…"
      : !state.value
        ? "Подключение…"
        : live.value
          ? "На связи"
          : "Резервное подключение",
  );
  let echo: Echo<"reverb"> | undefined,
    timer = 0,
    stopped = false,
    reading = false,
    again = false;
  const controller = new AbortController();
  function schedule() {
    window.clearTimeout(timer);
    if (!stopped)
      timer = window.setTimeout(refresh, (live.value || ended) && online.value ? 6500 : 1200);
  }
  let renewSessionAt = Date.now() + 15 * 60_000;
  async function request(payload?: Record<string, unknown>, queue = false, test = false) {
    const lightRead = !payload && path.startsWith("/join/") && Date.now() < renewSessionAt;
    const endpoint = test ? "/tests" : queue ? "/queue" : lightRead ? "/state" : "";
    const response = await fetch(path + endpoint, {
      method: payload ? "POST" : "GET",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-XSRF-TOKEN": xsrf(),
      },
      body: payload ? JSON.stringify(payload) : undefined,
      cache: "no-store",
      signal: AbortSignal.any([controller.signal, AbortSignal.timeout(6000)]),
    });
    if (stopped) return;
    if ([401, 403, 404, 419].includes(response.status)) {
      if (navigating()) return;
      state.value = undefined;
      shutdown();
      window.location.reload();
      return;
    }
    if (response.ok && !lightRead) renewSessionAt = Date.now() + 15 * 60_000;
    if (!response.ok) {
      if (response.status === 409 || response.status === 422) {
        const body = await response.json();
        if (test) {
          (payload?.quick ? quickError : testError).value = body.message;
          if (body.current) accept(body.current);
          const run = body.current?.[payload?.quick ? "quick" : "tests"]?.active;
          if (
            payload?.action === "answer" &&
            response.status === 409 &&
            run?.id === payload.run &&
            run?.task?.version === payload.version &&
            run?.task?.revision !== payload.revision
          ) {
            // The form shows both versions and offers a choice for this question.
            (payload.quick ? quickError : testError).value = "";
          }
          return response.status === 409 ? "conflict" : "invalid";
        }
        (queue ? queueError : problem).value = body.message;
        void refresh();
        return;
      }
      throw new Error("request");
    }
    const next: Snapshot = await response.json();
    if (stopped) return;
    accept(next);
    return "ok";
  }
  function accept(next: Snapshot) {
    if (next.closed && !ended) {
      if (navigating()) return;
      shutdown();
      window.location.reload();
      return;
    }
    const previous = state.value;
    if (
      !previous ||
      next.version > previous.version ||
      (next.version === previous.version && (next.tests?.now ?? 0) >= (previous.tests?.now ?? 0))
    )
      state.value = next;
    online.value = navigator.onLine;
  }
  const sendTest: TestSender = async (data) => {
    if (!online.value || stopped) return "offline";
    const error = data.quick ? quickError : testError;
    error.value = "";
    try {
      return (await request(data, false, true)) ?? "offline";
    } catch {
      online.value = false;
      error.value = "Сервер не подтвердил действие. Проверьте состояние после подключения.";
      void refresh();
      return "offline";
    }
  };
  async function refresh() {
    if (stopped) return;
    if (reading) {
      again = true;
      return;
    }
    reading = true;
    try {
      await request();
    } catch {
      online.value = false;
    } finally {
      reading = false;
      if (again) {
        again = false;
        void refresh();
      } else schedule();
    }
  }
  async function save(payload: Record<string, unknown>) {
    if (!state.value || saving.value || !online.value || stopped) return;
    saving.value = true;
    problem.value = "";
    try {
      await request(payload);
    } catch {
      online.value = false;
      problem.value = "Сохранение не подтверждено. После подключения проверьте отметку.";
      void refresh();
    } finally {
      saving.value = false;
    }
  }
  async function sendQueue(payload: Record<string, unknown>) {
    if (!state.value || queueBusy.value || !online.value || stopped) return false;
    queueBusy.value = true;
    queueError.value = "";
    try {
      await request(payload, true);
      return !stopped && !queueError.value;
    } catch {
      online.value = false;
      queueError.value = "Нет подтверждения. Проверьте очередь после подключения.";
      void refresh();
      return false;
    } finally {
      queueBusy.value = false;
    }
  }
  function offline() {
    online.value = false;
    live.value = false;
    echo?.disconnect();
  }
  function resume() {
    if (!document.hidden && navigator.onLine) {
      if (echo?.connector.pusher.connection.state === "disconnected")
        echo.connector.pusher.connect();
      void refresh();
    }
  }
  function shutdown() {
    stopped = true;
    controller.abort();
    window.clearTimeout(timer);
    echo?.disconnect();
    window.removeEventListener("offline", offline);
    window.removeEventListener("online", resume);
    document.removeEventListener("visibilitychange", resume);
  }
  onMounted(() => {
    window.addEventListener("offline", offline);
    window.addEventListener("online", resume);
    document.addEventListener("visibilitychange", resume);
    void refresh();
    if (ended) return;
    const tls = location.protocol === "https:";
    echo = new Echo({
      broadcaster: "reverb",
      Pusher,
      key: config.key,
      wsHost: location.hostname,
      wsPort: config.port,
      wsPath: tls && config.worker ? "/ws/" + config.worker : "",
      wssPort: Number(location.port) || 443,
      forceTLS: tls,
      enabledTransports: ["ws", "wss"],
      disableStats: true,
      authEndpoint: path + "/subscribe",
      auth: { headers: { "X-XSRF-TOKEN": xsrf(), Accept: "application/json" } },
    });
    echo.connector.pusher.connection.bind("state_change", ({ current }: { current: string }) => {
      if (current !== "connected") {
        live.value = false;
        schedule();
      }
    });
    echo
      .private(config.channel)
      .subscribed(() => {
        live.value = true;
        void refresh();
      })
      .error(() => {
        live.value = false;
        schedule();
      })
      .listen(".room.changed", ({ version }: { version: number }) => {
        if (version > (state.value?.version ?? 0)) void refresh();
      });
  });
  onUnmounted(shutdown);
  return {
    state,
    sendTest,
    quickError,
    sendQuick: (data: Record<string, unknown>) => sendTest({ ...data, quick: true }),
    testError,
    sendQueue,
    queueBusy,
    queueError,
    connection,
    saving,
    problem,
    online,
    save,
    refresh,
  };
}
