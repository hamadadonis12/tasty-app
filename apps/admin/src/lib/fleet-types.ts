/** The admin fleet endpoints' answers (routes/api_fleet.php). */
export type FleetSummary = {
  id: string;
  name: string;
  city: { id: string | null; name: string | null };
  status: "active" | "suspended";
  require_shift: boolean;
  is_tastylife?: boolean;
  contact_name: string | null;
  contact_phone: string | null;
  contact_email: string | null;
  drivers: number;
  online_drivers: number;
  members: number;
  created_at: string | null;
};

export type FleetDetail = FleetSummary & {
  suspended_reason: string | null;
  members_list: { id: number; name: string | null; email: string | null; role: "owner" | "dispatcher"; last_login_at: string | null }[];
  drivers_list: { id: string; name: string | null; kyc_status: string; availability: string; paused: boolean; vehicle_type: string | null }[];
};

export type FleetCash = {
  held: { currency: string; held_minor: number }[];
  recent: { kind: string; amount_minor: number; currency: string; note: string | null; occurred_at: string | null; by: string | null }[];
};
