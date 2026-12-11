const v = "playground-log", d = (e, ...r) => {
  T.dispatchEvent(
    new CustomEvent(v, {
      detail: {
        log: e,
        args: r
      }
    })
  );
}, E = (e, ...r) => {
  switch (typeof e.message == "string" ? Reflect.set(e, "message", c(e.message)) : e.message.message && typeof e.message.message == "string" && Reflect.set(
    e.message,
    "message",
    c(e.message.message)
  ), e.severity) {
    case o.Debug:
      console.debug(e.message, ...r);
      break;
    case o.Info:
      console.info(e.message, ...r);
      break;
    case o.Warn:
      console.warn(e.message, ...r);
      break;
    case o.Error:
      console.error(e.message, ...r);
      break;
    case o.Fatal:
      console.error(e.message, ...r);
      break;
    default:
      console.log(e.message, ...r);
  }
}, w = (e) => e instanceof Error ? [e.message, e.stack].join(`
`) : JSON.stringify(e, null, 2), g = [], f = (e) => {
  g.push(e);
}, l = (e) => {
  if (e.raw === !0)
    f(e.message);
  else {
    const r = M(
      typeof e.message == "object" ? w(e.message) : e.message,
      e.severity,
      e.prefix ?? n.JS
    );
    f(r);
  }
}, x = () => {
  g.length = 0;
}, m = "/wordpress/wp-content/debug.log", L = async (e) => await e.fileExists(m) ? await e.readFileAsText(m) : "", O = (e, r) => {
  let t = "";
  r.addEventListener("request.end", async () => {
    const s = await L(r), a = s.startsWith(t) ? s.substring(t.length) : s;
    t = s, a && e.logMessage({
      message: a,
      severity: o.Log,
      raw: !0
    });
  }), r.addEventListener("request.error", (s) => {
    s = s, s.error && (e.logMessage({
      message: `${s.error.message} ${s.error.stack}`,
      severity: o.Fatal,
      prefix: s.source === "request" ? n.PHP : n.WASM
    }), e.dispatchEvent(
      new CustomEvent(e.fatalErrorEvent, {
        detail: {
          logs: e.getLogs(),
          source: s.source
        }
      })
    ));
  });
}, o = {
  Fatal: { name: "fatal", level: 0 },
  Error: { name: "error", level: 1 },
  Warn: { name: "warn", level: 2 },
  Log: { name: "log", level: 3 },
  Info: { name: "info", level: 4 },
  Debug: { name: "debug", level: 5 }
}, n = {
  WASM: "Wasm Crash",
  PHP: "PHP",
  JS: "JavaScript"
};
class b extends EventTarget {
  // constructor
  constructor(r = []) {
    super(), this.fatalErrorEvent = "playground-fatal-error", this.severity = o.Info, this.handlers = r;
  }
  /**
   * Get all logs.
   * @returns string[]
   */
  getLogs() {
    return this.handlers.includes(l) ? [...g] : (this.error(`Logs aren't stored because the logToMemory handler isn't registered.
				If you're using a custom logger instance, make sure to register logToMemory handler.
			`), []);
  }
  /**
   * Log message with severity.
   *
   * @param log Log
   * @param args any
   */
  logMessage(r, ...t) {
    const s = {
      ...r,
      severity: r.severity ?? o.Log
    };
    for (const a of this.handlers)
      s.severity.level <= this.severity.level && a(s, ...t);
  }
  /**
   * Filter message based on severity
   * @param severity LogSeverity
   */
  setSeverityFilterLevel(r) {
    this.severity = r;
  }
  /**
   * Log message
   *
   * @param message any
   * @param args any
   */
  log(r, ...t) {
    this.logMessage(
      {
        message: r,
        severity: o.Log,
        prefix: n.JS,
        raw: !1
      },
      ...t
    );
  }
  /**
   * Log debug message
   *
   * @param message any
   * @param args any
   */
  debug(r, ...t) {
    this.logMessage(
      {
        message: r,
        severity: o.Debug,
        prefix: n.JS,
        raw: !1
      },
      ...t
    );
  }
  /**
   * Log info message
   *
   * @param message any
   * @param args any
   */
  info(r, ...t) {
    this.logMessage(
      {
        message: r,
        severity: o.Info,
        prefix: n.JS,
        raw: !1
      },
      ...t
    );
  }
  /**
   * Log warning message
   *
   * @param message any
   * @param args any
   */
  warn(r, ...t) {
    this.logMessage(
      {
        message: r,
        severity: o.Warn,
        prefix: n.JS,
        raw: !1
      },
      ...t
    );
  }
  /**
   * Log error message
   *
   * @param message any
   * @param args any
   */
  error(r, ...t) {
    this.logMessage(
      {
        message: r,
        severity: o.Error,
        prefix: n.JS,
        raw: !1
      },
      ...t
    );
  }
}
const P = () => {
  try {
    if (process.env.NODE_ENV === "test")
      return [l, d];
  } catch {
  }
  return [l, E, d];
}, T = new b(P()), c = (e) => e.replace(/\t/g, ""), M = (e, r, t) => {
  const s = /* @__PURE__ */ new Date(), a = new Intl.DateTimeFormat("en-GB", {
    year: "numeric",
    month: "short",
    day: "2-digit",
    timeZone: "UTC"
  }).format(s).replace(/ /g, "-"), y = new Intl.DateTimeFormat("en-GB", {
    hour: "2-digit",
    minute: "2-digit",
    second: "2-digit",
    hour12: !1,
    timeZone: "UTC",
    timeZoneName: "short"
  }).format(s), p = a + " " + y;
  return e = c(e), `[${p}] ${t} ${r.name}: ${e}`;
}, $ = (e, r) => {
  e.addEventListener(e.fatalErrorEvent, r);
}, S = (e, r) => {
  e.logMessage({
    message: `${r.message} in ${r.filename} on line ${r.lineno}:${r.colno}`,
    severity: o.Error
  });
}, u = (e, r) => {
  if (!(r != null && r.reason))
    return;
  const t = (r == null ? void 0 : r.reason.stack) ?? r.reason;
  e.logMessage({
    message: t,
    severity: o.Error
  });
};
let i = 0;
const W = (e) => {
  navigator.serviceWorker.addEventListener("message", (r) => {
    var t, s, a;
    ((t = r.data) == null ? void 0 : t.numberOfOpenPlaygroundTabs) !== void 0 && i !== ((s = r.data) == null ? void 0 : s.numberOfOpenPlaygroundTabs) && (i = (a = r.data) == null ? void 0 : a.numberOfOpenPlaygroundTabs, e.debug(
      `Number of open Playground tabs is: ${i}`
    ));
  });
};
let h = !1;
const k = (e) => {
  h || (W(e), !(typeof window > "u") && (window.addEventListener(
    "error",
    (r) => S(e, r)
  ), window.addEventListener(
    "unhandledrejection",
    (r) => u(e, r)
  ), window.addEventListener(
    "rejectionhandled",
    (r) => u(e, r)
  ), h = !0));
}, D = (e) => {
  e.addEventListener("activate", () => {
    e.clients.matchAll().then((r) => {
      const t = {
        numberOfOpenPlaygroundTabs: r.filter(
          // Only count top-level frames to get the number of tabs.
          (s) => s.frameType === "top-level"
        ).length
      };
      for (const s of r)
        s.postMessage(t);
    });
  });
};
export {
  n as LogPrefix,
  o as LogSeverity,
  b as Logger,
  $ as addCrashListener,
  x as clearMemoryLogs,
  O as collectPhpLogs,
  k as collectWindowErrors,
  m as errorLogPath,
  M as formatLogEntry,
  d as logEvent,
  v as logEventType,
  E as logToConsole,
  l as logToMemory,
  T as logger,
  g as logs,
  c as prepareLogMessage,
  D as reportServiceWorkerMetrics
};
//# sourceMappingURL=index.js.map
