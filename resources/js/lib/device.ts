/**
 * Sets the ellipzo_fp cookie: a short hash of a few browser traits
 * (screen size, time zone, language and the like). Ellipzo only uses it
 * to spot several accounts run from one device, and on its own it is a
 * weak signal: the server only counts it together with a matching IP.
 * Nothing here reads anything personal or draws on a canvas.
 */
export const FINGERPRINT_COOKIE = 'ellipzo_fp';

const ONE_YEAR_SECONDS = 60 * 60 * 24 * 365;

function timeZone(): string {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone ?? '';
    } catch {
        return '';
    }
}

export function fingerprintTraits(win: Window = window): string {
    const nav = win.navigator as Navigator & { deviceMemory?: number };
    const screen = win.screen;

    return [
        screen?.width,
        screen?.height,
        screen?.colorDepth,
        win.devicePixelRatio,
        timeZone(),
        nav.language,
        (nav.languages ?? []).join(','),
        nav.hardwareConcurrency,
        nav.deviceMemory,
        nav.platform,
        nav.maxTouchPoints,
    ]
        .map((value) => (value === undefined || value === null ? '' : String(value)))
        .join('|');
}

function toHex(buffer: ArrayBuffer): string {
    return Array.from(new Uint8Array(buffer))
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');
}

function currentCookie(doc: Document): string | null {
    const match = doc.cookie.split('; ').find((part) => part.startsWith(`${FINGERPRINT_COOKIE}=`));

    return match ? match.slice(FINGERPRINT_COOKIE.length + 1) : null;
}

export async function setDeviceFingerprintCookie(win: Window = window): Promise<string | null> {
    const subtle = win.crypto?.subtle;

    if (!subtle) {
        return null;
    }

    const digest = await subtle.digest('SHA-256', new TextEncoder().encode(fingerprintTraits(win)));
    const value = toHex(digest).slice(0, 32);

    if (currentCookie(win.document) !== value) {
        const secure = win.location.protocol === 'https:' ? '; Secure' : '';
        win.document.cookie = `${FINGERPRINT_COOKIE}=${value}; path=/; max-age=${ONE_YEAR_SECONDS}; SameSite=Lax${secure}`;
    }

    return value;
}
