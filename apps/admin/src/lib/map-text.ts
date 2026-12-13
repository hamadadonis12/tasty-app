/**
 * Words for a Leaflet tooltip, kept as words.
 *
 * Leaflet puts a tooltip given as a string into the page as HTML. The names
 * on the maps come from other people: a driver types their own name when
 * applying, a restaurant names itself and its branches, and a customer types
 * the neighbourhood of their address. A customer whose neighbourhood was
 * `<img src=x onerror=...>` ran their script in the console of every
 * administrator who pointed at their order on the live map (security review,
 * December 2026). Given an element instead, Leaflet adds it as it is, and
 * `textContent` never reads markup.
 */
export function mapText(text: string): HTMLElement {
  const span = document.createElement("span");
  span.textContent = text;
  return span;
}
