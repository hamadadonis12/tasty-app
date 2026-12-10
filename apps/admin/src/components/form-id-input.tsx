"use client";

import { useRef, useSyncExternalStore } from "react";

import { randomId } from "@/lib/random-id";

/**
 * Gives a form an id of its own once it is on the page (tracker G-129).
 *
 * Sent with the form as `form_id`, it makes the duplicate-protection key: a
 * double click, or a retry after a failure, repeats the id and the API acts
 * once, while a new form - drawn again after a success (a new `key`), or
 * after a reload - is a new request.
 *
 * The id is kept by React, not written into the field by hand: React
 * 19 writes an uncontrolled field's `defaultValue` back on every re-render,
 * which for a hidden field is its value, so an id set by hand was wiped as
 * soon as the form showed "working" and the action fell back to a key made
 * from the time. The server draws it empty and the browser fills it in as
 * the page comes to life, so the two pages agree; it is made once per form
 * and kept for as long as the form is on the page.
 */
export function FormIdInput() {
  const made = useRef<string | null>(null);
  const id = useSyncExternalStore(
    neverChanges,
    () => (made.current ??= randomId()),
    () => "",
  );

  return <input type="hidden" name="form_id" value={id} />;
}

/** The id has nothing to listen to: once made, it stays. */
function neverChanges(): () => void {
  return () => {};
}
