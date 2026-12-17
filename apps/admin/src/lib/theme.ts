/**
 * Light or dark (admin design close-out).
 *
 * The choice is kept on this computer only: "light", "dark", or "system" for
 * "the same as this computer" (the system setting, followed live when it
 * changes). Nothing stored means light: the portals open light by default
 * (portal design 2027). It is applied as <html data-theme="light|dark">,
 * which globals.css reads.
 *
 * THEME_SCRIPT runs in <head> before the page is drawn, so a dark page is
 * never first painted white. It is written as plain text because it runs
 * before React; the same rule is in resolveTheme() for the switcher and the
 * tests.
 */
export type ThemeChoice = "light" | "dark" | "system";

export const THEME_KEY = "tastylife.theme";

export function readChoice(stored: string | null | undefined): ThemeChoice {
  return stored === "dark" || stored === "system" ? stored : "light";
}

export function resolveTheme(choice: ThemeChoice, systemDark: boolean): "light" | "dark" {
  return choice === "system" ? (systemDark ? "dark" : "light") : choice;
}

export const THEME_SCRIPT = `(function(){try{var k=${JSON.stringify(THEME_KEY)};var m=window.matchMedia("(prefers-color-scheme: dark)");var apply=function(){var c=null;try{c=localStorage.getItem(k)}catch(e){}var d=c==="dark"||(c==="system"&&m.matches);document.documentElement.setAttribute("data-theme",d?"dark":"light")};apply();m.addEventListener("change",apply);window.addEventListener("storage",function(e){if(e.key===k)apply()})}catch(e){}})();`;
