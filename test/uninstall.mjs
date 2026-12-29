// Uninstalling leaves nothing of the plugin: its table, its options, what it kept with customers and on orders, and
// its tasks in the scheduler of WooCommerce, in every state (planned, finished, failed), which name customers and
// carry what was sent. Runs uninstall.php as WordPress does, without deleting the files, and activates the plugin
// again. Needs the shop of test/README.md with the plugin active and no agent connected.
//   WP=/path/to/wordpress WPCLI=/path/to/wp-cli.phar [PHP=php] node test/uninstall.mjs
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
const { WP, WPCLI, PHP = "php" } = process.env, PLUGIN = "connect-agent-for-woocommerce";
const wp = async (...a) => (await promisify(execFile)(PHP, [WPCLI, "--allow-root", `--path=${WP}`, ...a])).stdout.trim();
const php = code => wp("eval", code);
const tasks = () => php('global $wpdb; echo json_encode($wpdb->get_col("SELECT a.status FROM {$wpdb->prefix}actionscheduler_actions a JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug = \'connect-agent\' ORDER BY a.status"));').then(JSON.parse);
const kept = () => php('global $wpdb; echo json_encode(["table" => (bool) $wpdb->get_var("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = \'{$wpdb->prefix}xac_records\'"), "options" => array_values(array_filter(["xac_wc_key", "xac_wc_settings", "xac_wc_db", "xac_wc_welcome"], fn ($o) => get_option($o) !== false)), "users" => (int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key LIKE \'\\\\_xac\\\\_wc\\\\_%\'")]);').then(JSON.parse);

assert.equal(await wp("plugin", "get", PLUGIN, "--field=status"), "active");
assert.equal(await php('echo count((new Xac\\Wp\\DbStore())->due("connection", PHP_INT_MAX, 1));'), "0", "an agent is connected: this test would end that connection at its provider");
await php('as_unschedule_all_actions("", [], "connect-agent"); $u = get_user_by("login", "ana")->ID; update_user_meta($u, "_xac_wc_messages", [["id" => "t1", "text" => "x", "at" => time()]]);'
  + ' as_schedule_single_action(time() - 5, "xac_wc_send", [$u, "Order 1 is now: On hold.", "m-1", 1, 0], "connect-agent");' // finishes: nobody is connected
  + ' as_schedule_single_action(time() - 5, "xac_wc_look", ["not", "what", "it", "takes"], "connect-agent");' // fails
  + ' Xac\\Wp\\Notifications::watch($u, "t1", time() + 86400);'); // stays planned
await wp("action-scheduler", "run", "--hooks=xac_wc_send,xac_wc_look").catch(() => {});
const before = await tasks();
for (const status of ["complete", "failed", "pending"]) assert.ok(before.includes(status), `a ${status} task to begin with: ${before}`);
console.log("ok tasks of the plugin in the scheduler:", [...new Set(before)].join(", "));

await wp("plugin", "deactivate", PLUGIN);
try {
  await php(`uninstall_plugin("${PLUGIN}/${PLUGIN}.php");`);
  assert.deepEqual(await tasks(), []); console.log("ok uninstalled: none of its tasks is left in the scheduler");
  assert.deepEqual(await kept(), { table: false, options: [], users: 0 }); console.log("ok its table, its options and what it kept with customers are gone");
} finally {
  await wp("plugin", "activate", PLUGIN);
}
assert.equal(await wp("plugin", "get", PLUGIN, "--field=status"), "active");
console.log("Uninstall: passed");
