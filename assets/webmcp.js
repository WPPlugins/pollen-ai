/* Pollen WebMCP bridge (bundled with the plugin - no remote code is loaded).
 *
 * When an in-browser agent supports WebMCP (navigator.modelContext - Chrome
 * origin trial, consumed by Gemini-in-Chrome), this script registers the
 * store's Pollen catalog tools as page tools: it fetches the tool LIST (JSON
 * data) from the store's per-store Pollen MCP endpoint and each tool's
 * execute() proxies to a tools/call request. No executable code is ever
 * downloaded or evaluated - only JSON data. Browsers without WebMCP get a
 * no-op (feature-detected, fails closed). https://pollen.elytron.in
 *
 * Config is injected by the plugin via window.POLLEN_WEBMCP (mcpUrl, and an
 * optional Chrome origin-trial token once one is registered).
 */
(function () {
  "use strict";
  var cfg = (typeof window !== "undefined" && window.POLLEN_WEBMCP) || {};
  var MCP_URL = cfg.mcpUrl;
  if (cfg.trialToken) {
    try {
      var meta = document.createElement("meta");
      meta.httpEquiv = "origin-trial";
      meta.content = cfg.trialToken;
      document.head.appendChild(meta);
    } catch (e) {}
  }
  var mc = navigator.modelContext;
  if (!mc || !MCP_URL) return;
  var nextId = 0;
  function rpc(method, params) {
    return fetch(MCP_URL, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ jsonrpc: "2.0", id: ++nextId, method: method, params: params || {} }),
    })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data.error) throw new Error(data.error.message || "MCP error");
        return data.result;
      });
  }
  rpc("tools/list")
    .then(function (result) {
      var descriptors = ((result && result.tools) || []).map(function (t) {
        return {
          name: t.name,
          description: t.description,
          inputSchema: t.inputSchema,
          execute: function (args) {
            return rpc("tools/call", { name: t.name, arguments: args || {} });
          },
        };
      });
      if (!descriptors.length) return;
      try {
        if (typeof mc.registerTool === "function") {
          descriptors.forEach(function (d) { mc.registerTool(d); });
        } else if (typeof mc.provideContext === "function") {
          mc.provideContext({ tools: descriptors });
        }
      } catch (e) {}
    })
    .catch(function () {});
})();
