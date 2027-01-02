import Link from "next/link";

export default function NotFound() {
  return (
    <main className="flex min-h-screen items-center justify-center p-6">
      <div className="card max-w-[440px] p-6 text-center">
        <p className="display m-0 text-[22px] text-strong">404</p>
        <Link href="/" className="btn btn-primary mt-4">
          TastyLife Logistics
        </Link>
      </div>
    </main>
  );
}
