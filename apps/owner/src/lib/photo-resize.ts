/**
 * Dish photos made smaller in the browser before they are sent (restaurant
 * portal, "Menu table"). A phone photo is often 4000 pixels wide and several
 * megabytes, too slow on a mobile connection and over the server's 5 MB
 * limit. The server still checks the size and makes its own thumbnail and
 * medium copies; this only spares the upload.
 */

/** Longest edge sent to the server: twice the medium copy it makes. */
export const UPLOAD_EDGE = 1600;

/** Width and height that fit within `max` on the longest edge, never enlarged. */
export function fitWithin(width: number, height: number, max: number = UPLOAD_EDGE): { width: number; height: number } {
  if (width <= 0 || height <= 0) return { width: 0, height: 0 };
  const scale = Math.min(1, max / Math.max(width, height));
  return { width: Math.round(width * scale), height: Math.round(height * scale) };
}

/**
 * The photo as a JPEG no larger than UPLOAD_EDGE, or the file as it was when
 * this browser cannot redraw it (the server then does the work).
 */
export async function resizePhoto(file: File, max: number = UPLOAD_EDGE): Promise<File> {
  if (typeof createImageBitmap !== "function" || typeof document === "undefined") return file;

  try {
    const bitmap = await createImageBitmap(file);
    const size = fitWithin(bitmap.width, bitmap.height, max);
    if (size.width === bitmap.width && size.height === bitmap.height && file.size < 2_000_000) {
      bitmap.close();
      return file;
    }

    const canvas = document.createElement("canvas");
    canvas.width = size.width;
    canvas.height = size.height;
    const context = canvas.getContext("2d");
    if (context === null) return file;
    context.drawImage(bitmap, 0, 0, size.width, size.height);
    bitmap.close();

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/jpeg", 0.85));
    if (blob === null) return file;

    return new File([blob], file.name.replace(/\.[^.]+$/, "") + ".jpg", { type: "image/jpeg" });
  } catch {
    return file;
  }
}
