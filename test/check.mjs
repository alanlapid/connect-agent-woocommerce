// The conformance checker of the repository (xac-check) against the plugin, with a real connection to the demo provider.
// Same needs as e2e.mjs, and the port 4000 free.   XAC=... PLAYWRIGHT=... ORDER=<an order of ana> node test/check.mjs
import { spawn, spawnSync } from "node:child_process";
import { mkdtempSync, rmSync } from "node:fs";
const { XAC, PLAYWRIGHT, ORDER } = process.env, SHOP = "http://localhost:8080", SITE = "https://mystore.test";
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
  const r = spawnSync(process.execPath, ["conformance/xac-check.mjs", "site", `${SITE}/.well-known/agent-client/client.json`, "--map", `${SITE}=http://localhost:8080`, "--connection", saved, "--call", "order_status", "--args", JSON.stringify({ order_id: ORDER }), ...(process.env.REPORT ? ["--report", process.env.REPORT] : [])], { cwd: XAC, encoding: "utf8" });
  console.log(r.stdout, r.stderr, "exit", r.status);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect");
} finally { await chrome.close(); demo.removeAllListeners("exit"); demo.kill(); rmSync(dir, { recursive: true }); }
