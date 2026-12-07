import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, usePage } from '@inertiajs/react';

const STYLES_PAGE = `
@keyframes detailMenageEntree {
    from { opacity: 0; transform: translateY(14px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes detailMenageHalo {
    0%, 100% { transform: translate(0, 0) scale(1); opacity: .35; }
    50% { transform: translate(-16px, 12px) scale(1.12); opacity: .65; }
}
.detail-menage-entree {
    opacity: 0;
    animation: detailMenageEntree .55s cubic-bezier(.22, 1, .36, 1) forwards;
}
.detail-menage-ligne {
    opacity: 0;
    animation: detailMenageEntree .45s cubic-bezier(.22, 1, .36, 1) forwards;
}
.detail-menage-halo {
    animation: detailMenageHalo 9s ease-in-out infinite;
}
.detail-menage-action {
    transition: transform .2s ease, box-shadow .2s ease, background-color .2s ease;
}
.detail-menage-action:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 18px rgba(59, 34, 24, .14);
}
@media (prefers-reduced-motion: reduce) {
    .detail-menage-entree, .detail-menage-ligne, .detail-menage-halo {
        animation: none !important;
        opacity: 1 !important;
    }
    .detail-menage-action { transition: none !important; }
}
`;

const dateFr = (valeur) =>
    valeur
        ? new Date(valeur).toLocaleString('fr-FR', {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '—';

function ActionConfirmation({ menageId, type, donnee, enqueteursCibles }) {
    const form = useForm({ enqueteur_id: '' });
    const dejaAttribue = donnee.enqueteur_id !== null;

    const confirmer = (event) => {
        event.preventDefault();
        const enqueteur = enqueteursCibles.find(
            (cible) => String(cible.id) === String(form.data.enqueteur_id),
        );
        if (
            !enqueteur ||
            !window.confirm(`Confirmer que ${enqueteur.name} a effectué cette donnée ?`)
        ) {
            return;
        }

        form.post(
            route('suivi-enqueteurs.menages.confirmer', [
                menageId,
                type,
                donnee.id,
            ]),
            { preserveScroll: true },
        );
    };

    if (dejaAttribue) {
        return (
            <span className="text-sm text-green-800">
                Confirmée : {donnee.enqueteur?.name ?? `Enquêteur #${donnee.enqueteur_id}`}
            </span>
        );
    }

    if (enqueteursCibles.length === 0) {
        return <span className="text-sm text-gray-500">Aucun enquêteur associé aux collines du ménage.</span>;
    }

    return (
        <form onSubmit={confirmer} className="flex flex-wrap items-center gap-2">
            <select
                aria-label={`Enquêteur pour ${type} ${donnee.id}`}
                value={form.data.enqueteur_id}
                onChange={(event) => form.setData('enqueteur_id', event.target.value)}
                required
                className="max-w-64 rounded-xl border-[#E8D9C3] bg-[#FFFBF5] py-2 text-sm text-[#3B2218] shadow-sm transition focus:border-[#2F7D4F] focus:ring-[#2F7D4F]/20"
            >
                <option value="">Choisir l’enquêteur</option>
                {enqueteursCibles.map((enqueteur) => (
                    <option key={enqueteur.id} value={enqueteur.id}>
                        {enqueteur.name}{enqueteur.actif ? '' : ' (inactif)'}
                    </option>
                ))}
            </select>
            <button
                type="submit"
                disabled={form.processing || !form.data.enqueteur_id}
                className="detail-menage-action rounded-xl bg-gradient-to-r from-[#2F7D4F] to-[#25663F] px-4 py-2.5 text-xs font-bold text-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2F7D4F] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
            >
                {form.processing ? 'Confirmation…' : 'Confirmer'}
            </button>
        </form>
    );
}

function ActionConfirmationReponses({ menageId, donnees, enqueteursCibles }) {
    const form = useForm({ enqueteur_id: '' });
    const nombreAConfirmer = donnees.filter(
        (reponse) => reponse.enqueteur_id === null,
    ).length;

    const confirmer = (event) => {
        event.preventDefault();
        const enqueteur = enqueteursCibles.find(
            (cible) => String(cible.id) === String(form.data.enqueteur_id),
        );
        if (
            !enqueteur ||
            !window.confirm(
                `Confirmer que ${enqueteur.name} a effectué les ${nombreAConfirmer} réponse(s) sans enquêteur ?`,
            )
        ) {
            return;
        }

        form.post(
            route('suivi-enqueteurs.menages.reponses.confirmer', menageId),
            { preserveScroll: true },
        );
    };

    if (nombreAConfirmer === 0) {
        return <span className="text-sm text-green-800">Toutes les réponses sont confirmées.</span>;
    }

    if (enqueteursCibles.length === 0) {
        return <span className="text-sm text-gray-500">Aucun enquêteur associé aux collines du ménage.</span>;
    }

    return (
        <form onSubmit={confirmer} className="flex flex-wrap items-center gap-2">
            <select
                aria-label="Enquêteur pour toutes les réponses"
                value={form.data.enqueteur_id}
                onChange={(event) => form.setData('enqueteur_id', event.target.value)}
                required
                className="max-w-64 rounded-xl border-[#E8D9C3] bg-white py-2 text-sm text-[#3B2218] shadow-sm transition focus:border-[#2F7D4F] focus:ring-[#2F7D4F]/20"
            >
                <option value="">Choisir l’enquêteur</option>
                {enqueteursCibles.map((enqueteur) => (
                    <option key={enqueteur.id} value={enqueteur.id}>
                        {enqueteur.name}{enqueteur.actif ? '' : ' (inactif)'}
                    </option>
                ))}
            </select>
            <button
                type="submit"
                disabled={form.processing || !form.data.enqueteur_id}
                className="detail-menage-action rounded-xl bg-gradient-to-r from-[#2F7D4F] to-[#25663F] px-4 py-2.5 text-xs font-bold text-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2F7D4F] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
            >
                {form.processing
                    ? 'Confirmation…'
                    : `Confirmer les ${nombreAConfirmer} réponses sans enquêteur`}
            </button>
        </form>
    );
}

function SectionDonnees({
    titre,
    type,
    donnees,
    enqueteursCibles,
    menageId,
    vide,
    renderDetail,
    confirmerEnLot = false,
    animationDelay = '0ms',
}) {
    return (
        <section
            className="detail-menage-entree overflow-hidden rounded-2xl border border-[#E8D9C3]/80 bg-white shadow-sm"
            style={{ animationDelay }}
        >
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#EFE3D0] bg-[#FFFBF5] px-5 py-4 sm:px-6">
                <div>
                    <p className="text-[11px] font-bold uppercase tracking-[0.14em] text-[#9A7759]">
                        Données collectées
                    </p>
                    <h2 className="mt-1 font-semibold text-[#3B2218]">{titre}</h2>
                </div>
                {confirmerEnLot && donnees.length > 0 && (
                    <ActionConfirmationReponses
                        menageId={menageId}
                        donnees={donnees}
                        enqueteursCibles={enqueteursCibles}
                    />
                )}
            </div>
            {donnees.length === 0 ? (
                <p className="px-5 py-8 text-sm text-gray-500">{vide}</p>
            ) : (
                <div className="divide-y divide-gray-100">
                    {donnees.map((donnee, index) => (
                        <article
                            key={donnee.id}
                            className="detail-menage-ligne flex flex-wrap items-center justify-between gap-4 px-5 py-4 transition-colors hover:bg-[#FFFCF6]"
                            style={{ animationDelay: `${Math.min(index * 45, 450)}ms` }}
                        >
                            <div className="min-w-52 flex-1">
                                <p className="break-words font-semibold text-[#3B2218]">
                                    {renderDetail(donnee)}
                                </p>
                                <p className="mt-1 text-xs text-[#8B7864]">
                                    #{donnee.id} · {dateFr(donnee.created_at)}
                                </p>
                            </div>
                            {confirmerEnLot ? (
                                <span
                                    className={`rounded-full px-3 py-1.5 text-xs font-semibold ${
                                        donnee.enqueteur_id !== null
                                            ? 'bg-green-50 text-green-800'
                                            : 'bg-[#FFF4DD] text-[#9A5A11]'
                                    }`}
                                >
                                    {donnee.enqueteur_id !== null
                                        ? `Confirmée : ${donnee.enqueteur?.name ?? `Enquêteur #${donnee.enqueteur_id}`}`
                                        : 'En attente de confirmation groupée'}
                                </span>
                            ) : (
                                <ActionConfirmation
                                    menageId={menageId}
                                    type={type}
                                    donnee={donnee}
                                    enqueteursCibles={enqueteursCibles}
                                />
                            )}
                        </article>
                    ))}
                </div>
            )}
        </section>
    );
}

export default function Menage({ menage, enqueteursCibles }) {
    const { props } = usePage();
    const erreurs = Object.values(props.errors ?? {}).flat();
    const parcelles = menage.parcelles ?? [];
    const reponses = menage.reponses ?? [];
    const parcellesSansEnqueteur = parcelles.filter(
        (parcelle) => parcelle.enqueteur_id === null,
    ).length;
    const reponsesSansEnqueteur = reponses.filter(
        (reponse) => reponse.enqueteur_id === null,
    ).length;

    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight text-gray-800">
                    Confirmation des données du ménage
                </h2>
            }
        >
            <Head title={`Confirmation — ${menage.code_menage ?? `Ménage #${menage.id}`}`} />
            <style>{STYLES_PAGE}</style>

            <main className="min-h-full bg-gradient-to-b from-[#FAF4EA] via-[#FCFAF6] to-white py-8 sm:py-10">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <Link
                        href={route('suivi-enqueteurs.index')}
                        className="detail-menage-action inline-flex items-center gap-2 rounded-xl border border-[#E8D9C3] bg-white px-4 py-2.5 text-sm font-semibold text-[#5A4635] shadow-sm hover:bg-[#FFFBF5]"
                    >
                        <span aria-hidden="true">←</span>
                        Retour aux ménages à confirmer
                    </Link>

                    <section className="detail-menage-entree relative isolate overflow-hidden rounded-3xl bg-gradient-to-br from-[#5A2E1E] via-[#3B2218] to-[#26150E] px-6 py-7 text-white shadow-xl sm:px-9 sm:py-9">
                        <div className="detail-menage-halo absolute -right-12 -top-20 -z-10 h-72 w-72 rounded-full bg-[#D9A441]/40 blur-3xl" />
                        <div className="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-[#B8322A] via-[#D9A441] to-[#2F7D4F]" />
                        <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#F0D39B]">
                            Fiche de ménage
                        </p>
                        <div className="mt-3 flex flex-wrap items-end justify-between gap-5">
                            <div>
                                <h1 className="text-2xl font-bold tracking-tight sm:text-3xl">
                                    {menage.code_menage ?? `Ménage #${menage.id}`}
                                </h1>
                                <p className="mt-2 text-base text-white/85">
                                    {menage.prenom_chef_menage} {menage.nom_chef_menage}
                                </p>
                                <div className="mt-4 flex flex-wrap gap-2">
                                    {[
                                        ...(menage.colline ? [menage.colline] : []),
                                        ...(menage.collines ?? []),
                                    ]
                                        .filter(
                                            (colline, index, liste) =>
                                                liste.findIndex((element) => element.id === colline.id) === index,
                                        )
                                        .map((colline) => (
                                            <span
                                                key={colline.id}
                                                className="rounded-full border border-white/20 bg-white/10 px-3 py-1 text-xs font-medium text-white/90 backdrop-blur-sm"
                                            >
                                                {colline.nom}
                                            </span>
                                        ))}
                                </div>
                            </div>
                            <span className="rounded-2xl border border-white/15 bg-white/10 px-4 py-3 text-sm text-white/80 backdrop-blur-sm">
                                Ménage #{menage.id}
                            </span>
                        </div>
                    </section>

                    <section className="grid gap-4 sm:grid-cols-3">
                        {[
                            ['Parcelles', parcelles.length, parcellesSansEnqueteur, 'bg-[#FFF4DD]', 'text-[#9A5A11]'],
                            ['Réponses', reponses.length, reponsesSansEnqueteur, 'bg-[#FFF0EC]', 'text-[#9F3129]'],
                            ['À confirmer', parcellesSansEnqueteur + reponsesSansEnqueteur, null, 'bg-green-50', 'text-[#25663F]'],
                        ].map(([label, total, attente, fond, couleur], index) => (
                            <article
                                key={label}
                                className="detail-menage-entree rounded-2xl border border-[#E8D9C3]/80 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md"
                                style={{ animationDelay: `${90 + index * 80}ms` }}
                            >
                                <div className="flex items-center justify-between gap-3">
                                    <div>
                                        <p className="text-sm font-medium text-gray-500">{label}</p>
                                        <p className={`mt-2 text-3xl font-bold ${couleur}`}>{total}</p>
                                    </div>
                                    <span className={`grid h-11 w-11 place-items-center rounded-2xl ${fond}`}>
                                        <span className={`text-lg font-bold ${couleur}`}>
                                            {label === 'Parcelles' ? 'P' : label === 'Réponses' ? 'R' : '✓'}
                                        </span>
                                    </span>
                                </div>
                                {attente !== null && (
                                    <p className="mt-2 text-xs text-gray-500">
                                        {attente} sans enquêteur
                                    </p>
                                )}
                                {attente === null && (
                                    <p className="mt-2 text-xs text-gray-500">
                                        Parcelles et réponses non attribuées
                                    </p>
                                )}
                            </article>
                        ))}
                    </section>

                    {props.flash?.succes && (
                        <div className="detail-menage-entree rounded-xl border border-green-200 bg-green-50 p-4 text-sm font-medium text-green-800 shadow-sm">
                            {props.flash.succes}
                        </div>
                    )}
                    {erreurs.length > 0 && (
                        <div className="detail-menage-entree rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 shadow-sm" role="alert">
                            {erreurs[0]}
                        </div>
                    )}

                    <SectionDonnees
                        titre="Parcelles"
                        type="parcelle"
                        donnees={parcelles}
                        enqueteursCibles={enqueteursCibles}
                        menageId={menage.id}
                        vide="Aucune parcelle pour ce ménage."
                        animationDelay="220ms"
                        renderDetail={(parcelle) =>
                            `${parcelle.type_parcelle ?? 'Parcelle'}${parcelle.nombre_pieds != null ? ` · ${parcelle.nombre_pieds} pieds` : ''}`
                        }
                    />

                    <SectionDonnees
                        titre="Réponses au questionnaire"
                        type="reponse"
                        donnees={reponses}
                        enqueteursCibles={enqueteursCibles}
                        menageId={menage.id}
                        vide="Aucune réponse questionnaire pour ce ménage."
                        confirmerEnLot
                        animationDelay="300ms"
                        renderDetail={(reponse) =>
                            `${reponse.question?.libelle ?? 'Question inconnue'} · ${
                                reponse.valeur == null
                                    ? 'Sans réponse'
                                    : typeof reponse.valeur === 'string'
                                      ? reponse.valeur
                                      : JSON.stringify(reponse.valeur)
                            }`
                        }
                    />
                </div>
            </main>
        </AuthenticatedLayout>
    );
}
