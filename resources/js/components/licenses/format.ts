// Mise en forme commune aux écrans de licences

export const formatDate = (iso: string | null | undefined) =>
    iso
        ? new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-FR', {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
          })
        : '—';

export const formatMoney = (amount: number | null, currency = 'XAF') => {
    if (amount === null) {
        return '—';
    }

    const label = currency === 'XAF' ? 'FCFA' : currency;

    return `${new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 }).format(amount)} ${label}`;
};

/** « dans 12 j », « aujourd'hui », « depuis 3 j » */
export const formatDaysLeft = (days: number | null) => {
    if (days === null) {
        return 'sans échéance';
    }

    if (days === 0) {
        return "aujourd'hui";
    }

    if (days === 1) {
        return 'demain';
    }

    return days < 0 ? `expirée depuis ${-days} j` : `dans ${days} j`;
};

export const daysTone = (days: number | null) => {
    if (days === null) {
        return 'neutral' as const;
    }

    if (days < 0) {
        return 'danger' as const;
    }

    if (days < 30) {
        return 'danger' as const;
    }

    return days < 90 ? ('warning' as const) : ('success' as const);
};
