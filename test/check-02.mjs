// The conformance checker of the repository (xac-check) against the plugin with the drafts for v0.2 turned on in
// WooCommerce > Connect Agent (the passkey signature as "Check it when the provider sends one"). The demo provider
// connects under v0.1 and gives no passkey for the site, so this test writes one into the test shop's record of the
// connection, as the checker's --connection asks ("a key that your test deployment trusts"). Never on a real shop.
// Same needs as check.mjs, and WP and WPCLI.   XAC=... WP=... WPCLI=... PLAYWRIGHT=... ORDER=<an order of ana> node test/check-02.mjs
import { spawn, spawnSync } from "node:child_process";
import { mkdtempSync, rmSync, readFileSync, writeFileSync } from "node:fs";
import { generateKeyPairSync, randomBytes } from "node:crypto";
const { XAC, PLAYWRIGHT, ORDER, WP, WPCLI } = process.env, SHOP = "http://localhost:8080", SITE = "https://mystore.test";
const { chromium } = await import(PLAYWRIGHT ?? "playwright");
const dir = mkdtempSync("/tmp/xac-check-"), saved = `${dir}/conn.json`;
const demo = spawn(process.execPath, ["examples/demo/run.mjs", "--site", `${SITE}=http://localhost:8080`, "--save", saved], { cwd: XAC, env: { ...process.env, PROVIDER_PORT: "4000" }, stdio: ["ignore", "pipe", "inherit"] });
const chrome = await chromium.launch();
try {
  const setup = await new Promise((done, failed) => { let out = ""; demo.stdout.on("data", c => { out += c; const m = /http:\/\/provider\.localhost:4000\/setup\S+/.exec(out); if (m) done(m[0]); }); demo.on("exit", () => failed(new Error(out))); });
  const page = await chrome.newPage(), cdp = await page.context().newCDPSession(page); await cdp.send("WebAuthn.enable");
  await cdp.send("WebAuthn.addVirtualAuthenticator", { options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
  const press = name => page.getByRole("button", { name, exact: true }).first().click();
  await page.goto(setup); await press("Create account with a passkey"); await page.getByText("Your agent: alan@provider.test").first().waitFor();
  await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click(); await page.waitForLoadState("networkidle");
  await page.goto(`${SHOP}/my-account/connect-agent/`);
  await press("Connect Agent"); await page.getByLabel("Your agent’s address").fill("@alan@provider.test"); await press("Continue");
  await page.waitForLoadState("networkidle"); if (!await page.getByRole("button", { name: "Allow with passkey" }).count()) { console.log(page.url(), await page.locator("body").innerText()); }
  await press("Allow with passkey"); await page.getByText("@alan@provider.test").first().waitFor();
  const pair = generateKeyPairSync("ec", { namedCurve: "P-256" }), { kty, crv, x, y } = pair.publicKey.export({ format: "jwk" });
  const key = { type: "webauthn-1", rp_id: "provider.test", origin: "https://provider.test", credential_id: randomBytes(16).toString("base64url"), jwk: { kty, crv, x, y } };
  const set = spawnSync("php", [WPCLI, "--allow-root", `--path=${WP}`, "eval", `$k = Xac\\Wp\\Plugin::kit(); $h = $k->connections->ofAccount((string) get_user_by("login", "ana")->ID); $key = json_decode(base64_decode("${Buffer.from(JSON.stringify(key)).toString("base64")}"), true); echo $k->connections->update($h["id"], $h["value"]["grant"], fn ($v) => ["approvalKey" => $key] + $v) ? "key set" : "not set";`], { encoding: "utf8" });
  if (set.stdout.trim() !== "key set") throw new Error(`the test key was not written: ${set.stdout} ${set.stderr}`);
  writeFileSync(saved, JSON.stringify({ ...JSON.parse(readFileSync(saved, "utf8")), approvalKey: { credential_id: key.credential_id, rp_id: key.rp_id, origin: key.origin, privateJwk: pair.privateKey.export({ format: "jwk" }) } }), { mode: 0o600 });
  const r = spawnSync(process.execPath, ["conformance/xac-check.mjs", "site", `${SITE}/.well-known/agent-client/client.json`, "--map", `${SITE}=http://localhost:8080`, "--connection", saved, "--call", "order_status", "--args", JSON.stringify({ order_id: ORDER }), ...(process.env.REPORT ? ["--report", process.env.REPORT] : [])], { cwd: XAC, encoding: "utf8" });
  console.log(r.stdout, r.stderr, "exit", r.status);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect");
} finally { await chrome.close(); demo.removeAllListeners("exit"); demo.kill(); rmSync(dir, { recursive: true }); }
