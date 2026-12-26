import { cookies } from "next/headers";

const CITY_COOKIE = "tl_admin_city";

/** The city chosen in the top bar, or null for every city. Pages add it to API calls that accept it. */
export async function chosenCity(): Promise<string | null> {
  const value = (await cookies()).get(CITY_COOKIE)?.value ?? "";
  return /^[0-9a-f-]{36}$/i.test(value) ? value : null;
}

/** "?city_id=…" (or "&city_id=…") when a city is chosen, else "". */
export async function cityQuery(joiner: "?" | "&" = "?"): Promise<string> {
  const city = await chosenCity();
  return city ? `${joiner}city_id=${city}` : "";
}
