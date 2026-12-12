/**
 * The console's "App settings" and "Status page" (enterprise gaps A8). See
 * AppSettingsController and StatusPageController in the API.
 */
export type AppName = "customer" | "driver";
export type Platform = "android" | "ios";

export type VersionLimits = { minimum: string; latest: string; force: boolean; store_url: string | null };

export type AppSettings = {
  settings: {
    flags: string[];
    versions: Record<AppName, Record<Platform, VersionLimits>>;
    maintenance: { customer: boolean; driver: boolean; message_en: string; message_fr: string; until: string | null };
    support: { phone: string | null; email: string | null; whatsapp: string | null };
  };
  known_flags: { name: string; description: string }[];
  preview: Record<string, unknown>;
};

export type ComponentState = "operational" | "degraded" | "partial_outage" | "major_outage" | "maintenance";
export type IncidentStatus = "investigating" | "identified" | "monitoring" | "resolved";
export type IncidentImpact = "minor" | "major" | "maintenance";

export type StatusPageData = {
  updated_at: string;
  overall: ComponentState;
  components: { key: string; name: { en: string; fr: string }; state: ComponentState; note: string | null }[];
  incidents: {
    id: string;
    title: { en: string; fr: string };
    impact: IncidentImpact;
    status: IncidentStatus;
    components: string[];
    started_at: string | null;
    resolved_at: string | null;
    updates: { status: IncidentStatus; body: { en: string; fr: string }; at: string | null }[];
  }[];
  firing_alerts: { alertname: string; component: string; severity: string | null; summary: string | null; starts_at: string | null }[];
  overrides: Record<string, { state: ComponentState | null; note: string | null }>;
  webhook_configured: boolean;
};

export const APPS: AppName[] = ["customer", "driver"];
export const PLATFORMS: Platform[] = ["android", "ios"];
export const COMPONENT_STATES: ComponentState[] = ["operational", "degraded", "partial_outage", "major_outage", "maintenance"];
export const INCIDENT_STATUSES: IncidentStatus[] = ["investigating", "identified", "monitoring", "resolved"];
export const INCIDENT_IMPACTS: IncidentImpact[] = ["minor", "major", "maintenance"];
