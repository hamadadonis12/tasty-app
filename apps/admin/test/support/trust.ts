/** The trust and safety parts of the risk page (B4), empty: the answers the risk page's trust and safety parts get when a test is about something else. */
export function trustAnswer(path: string) {
  if (path.startsWith("/admin/risk/decisions")) return { body: { data: [], meta: { total: 0 } } };
  if (path.startsWith("/admin/risk/blocks")) return { body: { data: [] } };
  const rule = { enabled: true, max: 5, window_minutes: 60, action: "allow" };
  const scopes = { device: rule, ip: rule, phone: rule };
  const limits = { enabled: true, accounts_per_device: 1, accounts_per_phone: 1, accounts_per_payment: 1 };
  return {
    body: {
      data: {
        velocity: { orders: scopes, cancellations: scopes, failed_payments: scopes, signups: scopes, otp_requests: scopes },
        promo_limits: { discount_code: limits, first_order: limits, referral: limits },
        app_integrity: { enabled: true, failed_action: "hold", missing_action: "allow", max_age_minutes: 30 },
        mock_location: { enabled: true, count: 3, window_minutes: 60 },
        velocity_actions: {
          orders: ["allow", "step_up", "hold", "block"], cancellations: ["allow", "step_up", "hold", "block"],
          failed_payments: ["allow", "step_up", "hold", "block"], signups: ["allow", "block"], otp_requests: ["allow", "block"],
        },
        integrity_providers: { play_integrity: false, app_attest: false, device_check: false },
        integrity_configured: false,
      },
    },
  };
}

