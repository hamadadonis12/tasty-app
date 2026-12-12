/**
 * The restaurant operations answers (opening hours per channel, special
 * days, busy and pause, automatic acceptance, menus per branch), written
 * out here: the generated document types these fields only loosely (text
 * or "unknown"), so they are checked against the API code instead.
 */

export type Channel = "all" | "delivery" | "pickup";

export type BusyState = {
  extra_minutes: number;
  started_at: string | null;
  until: string | null;
  seconds_left: number;
};

export type PauseState = {
  id: string;
  started_at: string;
  until: string | null;
  seconds_left: number | null;
  reason: string;
};

export type SpecialDay = {
  id: string;
  date: string;
  channel: Channel;
  closed: boolean;
  opens_at: string | null;
  closes_at: string | null;
  note: string | null;
};

export type AutoAccept = {
  enabled: boolean;
  owner_choice: boolean;
  channels: ("delivery" | "pickup")[];
  preparation_minutes: number | null;
  default_preparation_minutes: number;
  /** "on" or "off" when TastyLife decided it for this branch. */
  set_by_tastylife: "on" | "off" | null;
  note: string | null;
};

export type Operations = {
  busy: BusyState | null;
  pause: PauseState | null;
  busy_choices: number[];
  pause_choices: number[];
  auto_accept: AutoAccept;
};

export type ServingTime = { weekday: number; starts_at: string; ends_at: string };

export type MenuSummary = {
  id: string;
  name: string;
  description: string | null;
  position: number;
  sold_here: boolean;
  branch_ids: string[];
  shared: boolean;
  section_count: number;
  serving_times: ServingTime[];
};

export type MenusPayload = {
  branch: { id: string; name: string };
  menus: MenuSummary[];
  branches: { id: string; name: string }[];
};
