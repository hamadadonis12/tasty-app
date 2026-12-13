/**
 * Which menu entries an account sees (staging report, finding 3).
 *
 * An entry needs one permission, or any one of a list. With no permissions
 * known - the account could not be read - the menu is empty rather than
 * full: a full menu of pages that each answer "You do not have access to
 * this" is what the staging test found.
 */
export type MenuNeeds = string | readonly string[];

export function allowed(needs: MenuNeeds, permissions: readonly string[] | null): boolean {
  if (permissions === null) return false;
  const list = typeof needs === "string" ? [needs] : needs;
  return list.some((permission) => permissions.includes(permission));
}

export function menuFor<I extends { needs: MenuNeeds }, S extends { items: I[] }>(
  sections: readonly S[],
  permissions: readonly string[] | null,
): S[] {
  return sections
    .map((section) => ({ ...section, items: section.items.filter((item) => allowed(item.needs, permissions)) }))
    .filter((section) => section.items.length > 0);
}
