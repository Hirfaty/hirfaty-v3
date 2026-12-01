/**
 * The session's CSRF token, which Laravel accepts as an X-XSRF-TOKEN header
 * on a plain `fetch` (Inertia's own requests send it themselves).
 */
export function csrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}
