/**
 * The Team page's data (tracker B1): administrators, their roles and cities,
 * and the roles themselves. Shapes of GET /admin/team and /admin/team/roles.
 */
export type TeamCity = { id: string; name: string };

export type TeamMember = {
  id: string;
  name: string;
  email: string | null;
  roles: { id: string; key: string; name: string }[];
  /** Empty: works in every city. */
  cities: TeamCity[];
  /** Null: never signed in (an invitation not yet accepted). */
  last_sign_in_at: string | null;
  two_factor_enabled: boolean;
  suspended: boolean;
  is_you: boolean;
};

export type TeamRole = {
  id: string;
  key: string;
  name: string;
  description: string | null;
  /** Ready-made: shown, not edited. */
  system: boolean;
  permissions: string[];
  members: number;
};

export type TeamPermission = { name: string; description: string; grantable: boolean };

export type TeamCatalogue = {
  roles: TeamRole[];
  areas: { area: string; permissions: TeamPermission[] }[];
  /** The cities the reader may give. */
  cities: TeamCity[];
  /** The reader works in some cities only and may not give "every city". */
  limited_to_cities: boolean;
};
