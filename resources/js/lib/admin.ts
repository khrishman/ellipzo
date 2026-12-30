export function roleLabel(role: string | null): string {
    if (!role) {
        return '';
    }
    return role
        .split('-')
        .map((word) => word[0].toUpperCase() + word.slice(1))
        .join(' ');
}

export const inputClass =
    'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900 disabled:opacity-50';
