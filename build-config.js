// Netlify build step: writes config.js from the site's environment variables,
// so the Supabase address and public key are not kept in the repository.
const fs = require("fs");
const url = process.env.SUPABASE_URL || "";
const key = process.env.SUPABASE_ANON_KEY || "";
if (!url || !key) {
  console.warn("SUPABASE_URL / SUPABASE_ANON_KEY are not set: the app will open without a database.");
}
fs.writeFileSync("config.js", "window.PROMAKER_CFG=" + JSON.stringify({ url, key }) + ";\n");
console.log("config.js written");
