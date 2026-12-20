/**
 * Every sentence the restaurant portal shows, in English and French.
 *
 * The sentences live in en.json and fr.json beside this file (tracker OP-20),
 * so a translator can work on them without reading TypeScript. This file only
 * loads them and gives them types: the keys come from English, and French is
 * checked against them, so a key added to English and forgotten in French
 * fails the type-check rather than reaching a kitchen in Kinshasa in the
 * wrong language. test/i18n.test.ts checks the two files hold exactly the
 * same keys and the same `{placeholders}`.
 *
 * Messages the API sends (errors, alert text, status labels) are not here:
 * the portal asks the API in the same language, so those arrive translated.
 */
// The import attribute is what Node's test runner needs to load JSON.
import enJson from "./en.json" with { type: "json" };
import frJson from "./fr.json" with { type: "json" };
import lnJson from "./ln.json" with { type: "json" };
import luaJson from "./lua.json" with { type: "json" };
import swJson from "./sw.json" with { type: "json" };

export type MessageKey = keyof typeof enJson;
export type Messages = { readonly [K in MessageKey]: string };

export const en: Messages = enJson;
export const fr: Messages = frJson;
// Lingala, Swahili and Tshiluba: the same keys, checked the same way.
export const ln: Messages = lnJson;
export const sw: Messages = swJson;
export const lua: Messages = luaJson;
