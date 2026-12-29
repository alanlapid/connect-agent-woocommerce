// The provider starter kit on this machine, as provider-kit/dev/server.mjs starts it, but with a signing key that the
// test holds: the checker's --connection needs the key that the shop pinned when the connection was made.
import http from "node:http";
import { createPrivateKey } from "node:crypto";
export const ISSUER = "https://provider.test", OWNER = "owner";

/** wrap: tests put a provider that misbehaves here, as provider-kit/dev/server.mjs allows. */
export async function startProvider({ XAC, port = 4000, shopPort = 8080, experimental, onError, wrap = x => x } = {}) {
  const { createStandalone } = await import(`${XAC}/provider-kit/standalone/server.mjs`), { createMemoryStore } = await import(`${XAC}/provider-kit/src/index.mjs`);
  const { newKey } = await import(`${XAC}/provider-kit/src/keys.mjs`), { random } = await import(`${XAC}/provider-kit/src/jose.mjs`);
  let listener; const server = http.createServer((req, res) => listener(req, res));
  await new Promise((done, failed) => server.once("error", failed).listen(port, "127.0.0.1", done));
  const browserOrigin = `http://localhost:${server.address().port}`, key = newKey();
  const made = createStandalone({ issuer: ISSUER, handle: "you@provider.test", name: "Your provider (development)", store: createMemoryStore({}), inboxOnly: false, onError, experimental,
    secrets: { pairwiseSecret: random(48), keyRing: { keys: [key], endorsements: [] } }, registrableDomain: host => host.split(".").slice(-2).join("."),
    development: true, local: { browserOrigin, origins: { "https://shop.test": `http://localhost:${shopPort}` } } });
  listener = wrap(made.listener);
  const stop = made.provider.start({ every: 200 }), { activeFrom, ...privateJwk } = key;
  return { ...made, browserOrigin, privateJwk, code: await made.account.setupCode(), close: () => { stop(); server.closeAllConnections(); return new Promise(done => server.close(done)); } };
}

/** A Chromium page with a virtual passkey device. keyOf(credentialId) gives the private key of one of its passkeys, as a JWK: only a test device hands that out. */
export async function passkeyPage(chrome) {
  const page = await (await chrome.newContext()).newPage(), cdp = await page.context().newCDPSession(page); await cdp.send("WebAuthn.enable");
  const { authenticatorId } = await cdp.send("WebAuthn.addVirtualAuthenticator", { options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
  const keyOf = async credentialId => {
    const { credentials } = await cdp.send("WebAuthn.getCredentials", { authenticatorId });
    const found = credentials.find(c => Buffer.from(c.credentialId, "base64").toString("base64url") === credentialId);
    return found && createPrivateKey({ key: Buffer.from(found.privateKey, "base64"), format: "der", type: "pkcs8" }).export({ format: "jwk" });
  };
  return { page, keyOf };
}
