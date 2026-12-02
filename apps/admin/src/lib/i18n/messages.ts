/**
 * Every sentence the admin console shows, in English and French.
 *
 * The sentences live in en.json and fr.json beside this file (tracker OP-20),
 * so a translator can work on them without reading TypeScript. This file only
 * loads them and gives them types: the keys come from English, which is the
 * source of truth, and French is checked against them - a key added to
 * English and not translated fails the type-check, and test/i18n.test.ts
 * checks the two files hold exactly the same keys and placeholders.
 * Placeholders are `{name}`; plural forms are "one|other".
 *
 * Messages the API sends - errors, status labels, role names - are not here:
 * the console asks the API in the same language, so they arrive translated.
 */
// The import attribute is what Node's test runner needs to load JSON.
import enJson from "./en.json" with { type: "json" };
import frJson from "./fr.json" with { type: "json" };

export type MessageKey = keyof typeof enJson;
export type Messages = { readonly [K in MessageKey]: string };

export const en: Messages = enJson;
export const fr: Messages = frJson;
