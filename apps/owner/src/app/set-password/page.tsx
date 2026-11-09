import { SetPasswordForm } from "@/components/set-password-form";

/**
 * Where an invitation or a reset email lands.
 *
 * The token and address come from the link. A server component reads them
 * and hands them to the form as hidden fields, so the page renders without
 * waiting on client-side routing to parse the URL.
 */
export default async function SetPasswordPage({
  searchParams,
}: {
  searchParams: Promise<{ token?: string; email?: string; kind?: string }>;
}) {
  const { token = "", email = "", kind = "reset" } = await searchParams;

  return (
    <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-6 py-12">
      <h1 className="text-2xl font-semibold">
        {kind === "invite" ? "Welcome to TastyLife" : "Choose a new password"}
      </h1>
      <p className="mt-1 text-sm text-black/60">
        {kind === "invite"
          ? "Choose the password you will use to sign in."
          : "Every device signed in to your account will be signed out."}
      </p>

      {token === "" || email === "" ? (
        <p className="mt-8 text-sm text-red-800">
          This link is incomplete. Open it again from the email, or ask for a new one.
        </p>
      ) : (
        <SetPasswordForm token={token} email={email} />
      )}
    </main>
  );
}
