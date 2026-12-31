// Hardened white-label Cloudflare Worker proxy for Malibu AI resellers.
//
// Rules:
// - Allowlists ONLY the four inference/model routes below (404 everything else).
// - Forwards ONLY Authorization, x-api-key, Content-Type, Accept, anthropic-version.
// - Strips Cookie, X-Demo-Token, X-Malibu-*, and X-MacProvider-* headers.
// - Never embeds a provisioning key (mp_prov1...).
// - Streams request/response bodies directly with zero logging.

const UPSTREAM_ORIGIN = "https://api.malibu.tech";

const ALLOWED_ROUTES = new Set([
  "POST /v1/chat/completions",
  "POST /v1/messages",
  "POST /v1/responses",
  "GET /v1/models",
]);

const ALLOWED_HEADERS = [
  "authorization",
  "x-api-key",
  "content-type",
  "accept",
  "anthropic-version",
];

function isBlockedHeader(name) {
  const lower = name.toLowerCase();
  return (
    lower === "cookie" ||
    lower === "x-demo-token" ||
    lower.startsWith("x-malibu-") ||
    lower.startsWith("x-macprovider-")
  );
}

export default {
  async fetch(request) {
    const url = new URL(request.url);
    const routeKey = `${request.method.toUpperCase()} ${url.pathname}`;
    if (!ALLOWED_ROUTES.has(routeKey)) {
      return new Response(JSON.stringify({ error: { code: "not_found", message: "Not found" } }), {
        status: 404,
        headers: { "content-type": "application/json" },
      });
    }

    const headers = new Headers();
    for (const name of ALLOWED_HEADERS) {
      if (isBlockedHeader(name)) continue;
      const value = request.headers.get(name);
      if (value !== null) {
        headers.set(name, value);
      }
    }

    const upstreamUrl = new URL(url.pathname + url.search, UPSTREAM_ORIGIN);
    const init = {
      method: request.method,
      headers,
      redirect: "manual",
    };
    if (request.method !== "GET" && request.method !== "HEAD") {
      init.body = request.body;
    }

    const upstream = await fetch(upstreamUrl.toString(), init);
    return new Response(upstream.body, {
      status: upstream.status,
      statusText: upstream.statusText,
      headers: upstream.headers,
    });
  },
};
