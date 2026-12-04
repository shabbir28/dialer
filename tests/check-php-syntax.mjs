import assert from "node:assert/strict";
import { readdir, readFile } from "node:fs/promises";
import { fileURLToPath } from "node:url";
import { join } from "node:path";
import PhpParser from "php-parser";

const root = fileURLToPath(new URL("../backend/", import.meta.url));
const parser = new PhpParser({ parser: { version: "8.4", suppressErrors: false } });
const skipped = new Set(["vendor", "storage", "bootstrap/cache", "node_modules"]);
let parsed = 0;

async function checkDirectory(relative) {
  for (const entry of await readdir(join(root, relative), { withFileTypes: true })) {
    const name = relative ? relative + "/" + entry.name : entry.name;
    if (skipped.has(name)) continue;
    if (entry.isDirectory()) {
      await checkDirectory(name);
    } else if (entry.isFile() && (name.endsWith(".php") || name === "artisan")) {
      const source = await readFile(join(root, name), "utf8");
      parser.parseCode(source, name);
      parsed++;
    }
  }
}

await checkDirectory("");
assert.ok(parsed > 0, "No application PHP files found");
console.log(`Parsed ${parsed} application PHP files with php-parser. Run native PHP lint and PHPUnit for runtime verification.`);
