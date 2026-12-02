/**
 * TypeScript types for the TastyLife API, generated from the OpenAPI document
 * the API publishes (apps/api/api.json) - tracker NF-128.
 *
 * The portals' data types used to be written by hand, and had drifted: the
 * admin console read `kind` and `uploaded_at` on driver documents that the API
 * sends as `type` and `reviewed_at`, and a verification history with
 * `decided_by` that the API never had. Types taken from the document cannot
 * drift that way, because CI regenerates them and fails when they differ.
 *
 * The document is produced by reading the Laravel code, and some of its
 * guesses are wrong (a boolean typed as a string, a list typed as "anything").
 * A portal corrects those with {@link Corrected}, which only accepts fields
 * the API actually has, so a correction cannot invent one.
 *
 *   pnpm --filter @tastylife/types generate   # after apps/api/api.json changes
 */
import type { operations } from "./generated/api";

export type { components, operations, paths } from "./generated/api";

/** An operation's name, as the API's route names it: "owner.branches.menu". */
export type OperationId = keyof operations;

type JsonOf<R> = R extends { content: { "application/json": infer J } } ? J : never;

type SuccessJson<Op> = Op extends { responses: infer Rs }
  ? JsonOf<Rs[Extract<keyof Rs, 200 | 201 | 202>]>
  : never;

/**
 * The document describes `{data, meta}` loosely: beside the real shape it
 * lists a bare string, and a second branch whose `data` is a map of strings.
 * Neither is ever sent; both are dropped here. A shape with named fields is
 * always kept.
 */
type WithoutNoise<T> = T extends string
  ? never
  : T extends Record<string, string>
    ? string extends keyof T
      ? never
      : T
    : T;

type DataOf<J> = J extends { data: infer D } ? D : never;

/** What an operation answers in `data` on success. */
export type ResponseData<Id extends OperationId> = WithoutNoise<DataOf<SuccessJson<operations[Id]>>>;

/** One element of a list answer. */
export type ResponseItem<Id extends OperationId> = ResponseData<Id> extends readonly (infer Item)[] ? Item : never;

/** What an operation takes as a JSON body. */
export type RequestBody<Id extends OperationId> = operations[Id] extends {
  requestBody?: { content: { "application/json": infer B } };
}
  ? B
  : never;

/**
 * A generated shape with some fields' types replaced.
 *
 * For where the document is wrong about a type and the API code says
 * otherwise. Only fields the generated shape has may be replaced, so the
 * list of fields still comes from the API.
 */
export type Corrected<T, Fix extends { [K in keyof Fix]: K extends keyof T ? unknown : never }> = Omit<T, keyof Fix> &
  Fix;

/**
 * Compile-time check that two shapes name the same fields.
 *
 * For the answers the document does not describe yet (it says "an object"),
 * where a portal still has to write the type out: `true` only when nothing
 * is missing on either side.
 */
export type SameFields<A, B> = [Exclude<keyof A, keyof B>, Exclude<keyof B, keyof A>] extends [never, never]
  ? true
  : { onlyInPortal: Exclude<keyof A, keyof B>; onlyInApi: Exclude<keyof B, keyof A> };

/**
 * Fails to compile unless given `true`: `Assert<SameFields<Mine, Theirs>>`.
 * The error names the fields that differ.
 */
export type Assert<T extends true> = T;
