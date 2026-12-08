/**
 * A city's proof-of-delivery rule from the cities form (feature #41):
 * "platform" follows the platform setting (null), "required" or "optional"
 * decide for the city. Left out when the form does not carry the choice.
 */
export function proofPhotoRule(form: FormData): { proof_photo_required?: boolean | null } {
  const choice = form.get("proof_photo_required");
  if (choice === "required") return { proof_photo_required: true };
  if (choice === "optional") return { proof_photo_required: false };
  if (choice === "platform") return { proof_photo_required: null };
  return {};
}
