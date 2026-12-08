import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT = path.resolve(__dirname, "..");

let failures = 0;
let passes = 0;

function check(label, condition, detail = "") {
  if (condition) {
    passes += 1;
    console.log(`PASS  ${label}`);
  } else {
    failures += 1;
    console.error(`FAIL  ${label}${detail ? ` :: ${detail}` : ""}`);
  }
}

function read(relPath) {
  const full = path.join(ROOT, relPath);
  if (!fs.existsSync(full)) {
    throw new Error(`Missing required file: ${relPath}`);
  }
  return fs.readFileSync(full, "utf8");
}

// 1. Plugin PHP 8.1+ & WooCommerce HPOS checks
const phpRel = "woocommerce-plugin/mercer-loom-spec-cart/mercer-loom-spec-cart.php";
const php = read(phpRel);

check("PHP declares strict_types=1", /declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/.test(php));
check("PHP declares Requires at least: 6.6", /Requires at least:\s*6\.6/i.test(php));
check("PHP guards ABSPATH direct access", /defined\s*\(\s*['"]ABSPATH['"]\s*\)\s*\|\|\s*exit\s*;/.test(php));
check("PHP declares Requires Plugins: woocommerce", /Requires Plugins:\s*woocommerce/i.test(php));
check(
  "PHP declares WooCommerce HPOS custom_order_tables compatibility",
  php.includes("FeaturesUtil::declare_compatibility") && php.includes("'custom_order_tables'")
);
check("PHP hooks woocommerce_add_cart_item_data", php.includes("woocommerce_add_cart_item_data"));
check("PHP hooks woocommerce_get_item_data", php.includes("woocommerce_get_item_data"));
check("PHP hooks woocommerce_checkout_create_order_line_item", php.includes("woocommerce_checkout_create_order_line_item"));
check("PHP hooks woocommerce_before_calculate_totals", php.includes("woocommerce_before_calculate_totals"));
check("PHP captures immutable _ml_base_price for re-entry & sale price safety", php.includes("'_ml_base_price'") && php.includes("array_key_exists( self::BASE_PRICE_KEY"));
check("PHP shares unified is_configurable_product() eligibility & disables archive ajax_add_to_cart", php.includes("is_configurable_product(") && php.includes("'ajax_add_to_cart'"));
check("PHP hooks woocommerce_order_again_cart_item_data with raw option keys", php.includes("woocommerce_order_again_cart_item_data") && php.includes("'_ml_finish_key'") && php.includes("'_ml_voltage_key'") && php.includes("'_ml_dimming_key'"));
check("PHP hooks woocommerce_store_api_checkout_update_order_meta for Block Checkout parity", php.includes("woocommerce_store_api_checkout_update_order_meta") && php.includes("delete_meta_data("));
check("PHP uses net post-coupon get_cart_contents_total() and destination freight zone resolver", php.includes("get_cart_contents_total()") && php.includes("resolve_freight_zone("));
check("PHP registers REST endpoint with native JSON schema & nonce check", php.includes("register_rest_route") && php.includes("wp_verify_nonce") && php.includes("'minimum'") && php.includes("'maximum'") && php.includes("'enum'"));
check("PHP enforces escaping helpers (esc_html, esc_attr, wp_kses_post)", php.includes("esc_html") && php.includes("esc_attr") && php.includes("wp_kses_post"));
const phpWithoutComments = php
  .replace(/\/\*[\s\S]*?\*\//g, "")
  .replace(/\/\/[^\n]*/g, "");

check(
  "PHP avoids legacy update_post_meta() order writes",
  !/update_post_meta\s*\(/.test(phpWithoutComments),
  "Found update_post_meta() call in PHP plugin"
);
check("PHP uses HPOS CRUD $order->update_meta_data()", php.includes("$order->update_meta_data("));

// 2. theme.json v3 lock checks
const themeJsonRaw = read("woocommerce-plugin/mercer-loom-spec-cart/theme/theme.json");
let themeJson = null;
try {
  themeJson = JSON.parse(themeJsonRaw);
} catch (err) {
  check("theme.json is valid JSON", false, err.message);
}

if (themeJson) {
  check("theme.json is valid JSON", true);
  check("theme.json uses schema version 3", themeJson.version === 3);
  check("theme.json locks defaultFontSizes: false", themeJson.settings?.typography?.defaultFontSizes === false);
  check("theme.json locks defaultSpacingSizes: false", themeJson.settings?.spacing?.defaultSpacingSizes === false);
  check("theme.json locks color.custom: false", themeJson.settings?.color?.custom === false);
  check("theme.json avoids pure #FFFFFF surface tokens", !/#fff(?:fff)?\b/i.test(themeJsonRaw));
}

// 3. HTML checks across preview + 3 slides
const htmlTargets = [
  { rel: "preview/index.html", isSlide: false },
  { rel: "slides/slide-1.html", isSlide: true },
  { rel: "slides/slide-2.html", isSlide: true },
  { rel: "slides/slide-3.html", isSlide: true }
];

for (const target of htmlTargets) {
  const html = read(target.rel);
  check(`${target.rel} includes noindex robots meta`, /<meta\s+name="robots"\s+content="noindex,\s*nofollow,\s*noarchive,\s*nosnippet">/i.test(html));
  check(`${target.rel} has balanced html/head/body tags`, /<html\b/.test(html) && /<\/html>/.test(html) && /<head\b/.test(html) && /<\/head>/.test(html) && /<body\b/.test(html) && /<\/body>/.test(html));
  check(`${target.rel} includes global [hidden] override`, /\[hidden\]\s*\{\s*display:\s*none\s*!important;\s*\}/.test(html));
  check(`${target.rel} includes ::selection and :focus-visible`, html.includes("::selection") && html.includes(":focus-visible"));
  check(`${target.rel} includes prefers-reduced-motion rule`, html.includes("prefers-reduced-motion"));
  check(`${target.rel} enforces overflow-x: clip`, /overflow-x:\s*clip/.test(html));
  check(`${target.rel} disables code/mono ligatures`, /font-variant-ligatures:\s*none/.test(html));
  check(`${target.rel} avoids pure #FFFFFF/#fff hex colors`, !/#fff(?:fff)?\b/i.test(html));
  check(`${target.rel} avoids gradients and glassmorphism`, !/(linear-gradient|radial-gradient|conic-gradient|backdrop-filter)/i.test(html));
  check(`${target.rel} has zero photo captions (<figcaption>)`, !/<figcaption\b/i.test(html));

  // Verify local image references exist on disk
  const imgMatches = [...html.matchAll(/<img[^>]+src="([^"]+)"/gi)];
  for (const m of imgMatches) {
    const src = m[1];
    const resolved = path.resolve(path.dirname(path.join(ROOT, target.rel)), src);
    check(`${target.rel} local image exists (${src})`, fs.existsSync(resolved), resolved);
  }

  if (target.isSlide) {
    check(`${target.rel} enforces 1600px x 1200px canvas`, html.includes("width: 1600px;") && html.includes("height: 1200px;"));
    check(`${target.rel} enforces overflow: hidden`, /overflow:\s*hidden;/.test(html));
    if (target.rel === "slides/slide-1.html") {
      check(`${target.rel} uses full-bleed espresso cover framing`, html.includes("#16120F") && /padding:\s*28px\s+36px\s+32px;/.test(html));
    } else {
      check(`${target.rel} enforces 72px safe outer padding`, /padding:\s*72px;/.test(html));
    }
  } else {
    check(`${target.rel} implements accessible cart drawer (role="dialog", aria-modal, inert)`, html.includes('role="dialog"') && html.includes('aria-modal="true"') && html.includes("pageShell.inert"));
  }
}

// 3b. Verify all 4 staged studio & architectural images exist in both preview/assets and slides/assets
const requiredAssets = [
  "mercer-loom-sconce.jpg",
  "mercer-loom-bronze.jpg",
  "mercer-loom-nickel.jpg",
  "mercer-loom-corridor.jpg"
];

for (const asset of requiredAssets) {
  const previewPath = path.join(ROOT, "preview/assets", asset);
  const slidePath = path.join(ROOT, "slides/assets", asset);
  check(`preview/assets/${asset} exists on disk`, fs.existsSync(previewPath), previewPath);
  check(`slides/assets/${asset} exists on disk`, fs.existsSync(slidePath), slidePath);
}

// 4. Global hygiene checks across all deliverables (zero em dashes, zero AI mentions, zero contact leaks)
const textFiles = [
  phpRel,
  "woocommerce-plugin/mercer-loom-spec-cart/theme/theme.json",
  "preview/index.html",
  "slides/slide-1.html",
  "slides/slide-2.html",
  "slides/slide-3.html",
  "README.md",
  "UPWORK-COPY.md"
];

const aiPattern = /\b(claude|codex|gemini|chatgpt|openai|anthropic|llm|artificial intelligence|ai-generated|ai-assisted|prompt engineering)\b/i;
const contactPattern = /(mailto:|tel:|github\.com|@gmail\.com|@outlook\.com|linkedin\.com)/i;

for (const rel of textFiles) {
  const content = read(rel);
  check(`${rel} contains zero em dashes`, !content.includes("\u2014"), "Found U+2014 em dash");
  check(`${rel} contains zero AI/LLM mentions`, !aiPattern.test(content), `Matched: ${content.match(aiPattern)?.[0] || ""}`);
  check(`${rel} contains zero contact/GitHub leaks`, !contactPattern.test(content), `Matched: ${content.match(contactPattern)?.[0] || ""}`);
}

// 5. Upwork copy constraints
const upwork = read("UPWORK-COPY.md");
const titleMatch = upwork.match(/## Title[^\n]*\n([^\n]+)/);
const roleMatch = upwork.match(/## Role[^\n]*\n([^\n]+)/);
const descMatch = upwork.match(/## Description[^\n]*\n([\s\S]*?)\n## Skills/);
const skillsMatch = upwork.match(/## Skills[^\n]*\n([\s\S]*)$/);

const title = titleMatch ? titleMatch[1].trim() : "";
const role = roleMatch ? roleMatch[1].trim() : "";
const desc = descMatch ? descMatch[1].trim() : "";
const skills = skillsMatch
  ? skillsMatch[1]
      .split("\n")
      .map((line) => line.replace(/^-\s*/, "").trim())
      .filter(Boolean)
  : [];

check(`UPWORK-COPY.md Title <= 70 chars (actual: ${title.length})`, title.length > 0 && title.length <= 70);
check(`UPWORK-COPY.md Role present (${role})`, role.length > 0);
check(`UPWORK-COPY.md Description <= 580 chars (actual: ${desc.length})`, desc.length > 0 && desc.length <= 580);
check(`UPWORK-COPY.md labels honest concept specimen`, /concept portfolio specimen|fictional/i.test(desc));
check(`UPWORK-COPY.md has exactly 5 skills (actual: ${skills.length})`, skills.length === 5);

console.log(`\nSummary: ${passes} passed, ${failures} failed.`);
if (failures > 0) {
  process.exit(1);
}
