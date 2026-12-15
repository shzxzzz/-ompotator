import { computed, onMounted, onUnmounted, ref } from "vue";
import { router } from "@inertiajs/vue3";
import Echo from "laravel-echo";
import Pusher from "pusher-js";

export type LiveConfig = { key: string; port: number; channel: string };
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
type Snapshot = {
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

export function useAttendance(config: LiveConfig) {
  const path = location.pathname.replace(/\/$/, "") + "/attendance";
  const state = ref<Snapshot>(),
    saving = ref(false),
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
    if (!stopped) timer = window.setTimeout(refresh, live.value && online.value ? 6500 : 1200);
  }
  async function request(payload?: Record<string, unknown>) {
    const response = await fetch(path, {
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
    if ([401, 403, 419].includes(response.status)) {
      state.value = undefined;
      shutdown();
      router.reload();
      return;
    }
    if (!response.ok) {
      if (response.status === 409 || response.status === 422) {
        problem.value = (await response.json()).message;
        void refresh();
        return;
      }
      throw new Error("request");
    }
    const next: Snapshot = await response.json();
    if (stopped) return;
    if (!state.value || next.version >= state.value.version) state.value = next;
    online.value = true;
  }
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
    const tls = location.protocol === "https:";
    echo = new Echo({
      broadcaster: "reverb",
      Pusher,
      key: config.key,
      wsHost: location.hostname,
      wsPort: config.port,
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
  return { state, connection, saving, problem, online, save, refresh };
}
