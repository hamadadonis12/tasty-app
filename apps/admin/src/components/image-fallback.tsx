"use client";

import { useEffect } from "react";

const PLACEHOLDER = "/brand/no-photo.svg";

/**
 * A photo that cannot load (a removed file, or an address the page may not
 * load from) shows a quiet "no photo" tile instead of the browser's broken
 * image and its alt text.
 */
export function ImageFallback() {
  useEffect(() => {
    const swap = (img: HTMLImageElement) => {
      if (img.dataset.fallback || img.src.endsWith(PLACEHOLDER)) return;
      img.dataset.fallback = "1";
      img.alt = "";
      img.src = PLACEHOLDER;
    };
    // Photos that already failed before this ran.
    document.querySelectorAll("img").forEach((img) => {
      if (img.complete && img.naturalWidth === 0 && img.getAttribute("src")) swap(img);
    });
    const onError = (event: Event) => {
      if (event.target instanceof HTMLImageElement) swap(event.target);
    };
    document.addEventListener("error", onError, true);
    return () => document.removeEventListener("error", onError, true);
  }, []);
  return null;
}
