/**
 * Gives a form an id of its own once it is on the page (tracker G-129).
 *
 * Sent with the form, it makes the duplicate-protection key: a double click
 * or a resent form repeats the id and the API acts once, while a new form -
 * drawn again after a success, or after a reload - is a new request. Filled
 * in the browser rather than on the server, so the page the server drew and
 * the page the browser shows agree.
 */
export function fillFormId(input: HTMLInputElement | null): void {
  if (input !== null && input.value === "") {
    input.value = crypto.randomUUID();
  }
}
