/**
 * Who may press "Show number" for a customer's or driver's full phone
 * number. The API checks again; this only decides whether the button is
 * drawn. Kept free of Next.js imports for the tests.
 */
export const CONTACT_REVEAL_PERMISSION = "admin.contact.reveal";

/** `null` when the console could not tell who is signed in: the API decides. */
export function mayRevealPhone(permissions: string[] | null): boolean {
  return permissions === null || permissions.includes(CONTACT_REVEAL_PERMISSION);
}
