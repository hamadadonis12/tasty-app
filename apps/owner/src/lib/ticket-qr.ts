import QRCode from "qrcode";
import { headers } from "next/headers";

/**
 * The QR code printed on a kitchen ticket (restaurant portal, "Kitchen
 * tickets"): a link to the order's page in this portal, so whoever holds the
 * ticket (the counter, a runner, the manager) scans it with the tablet or a
 * phone and lands on the order. The address is this portal's own, from the
 * request, so it is right in every environment.
 *
 * An SVG string, drawn crisp at any printer resolution. Null when it cannot
 * be made: the ticket still prints, with the reference in large letters.
 */
export async function ticketQr(orderId: string): Promise<string | null> {
  try {
    return await QRCode.toString(await orderLink(orderId), { type: "svg", margin: 0, errorCorrectionLevel: "M" });
  } catch {
    return null;
  }
}

/** The order's page in this portal, from the request's own address. */
export async function orderLink(orderId: string): Promise<string> {
  const list = await headers();
  const host = list.get("x-forwarded-host") ?? list.get("host");
  const proto = (list.get("x-forwarded-proto") ?? "https").split(",")[0].trim();
  const path = `/orders/${encodeURIComponent(orderId)}`;

  return host ? `${proto}://${host.split(",")[0].trim()}${path}` : path;
}
