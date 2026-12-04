import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

const ROLES = {
    superviseur_national: 'Superviseur national',
    superviseur_provincial: 'Superviseur provincial',
    superviseur_communal: 'Superviseur communal',
};

function CarteTotal({ label, valeur, detail, couleur }) {
    return (
        <div className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
            <p className="text-sm font-medium text-gray-500">{label}</p>
            <p className={`mt-2 text-3xl font-bold ${couleur}`}>{valeur}</p>
            <p className="mt-1 text-xs text-gray-400">{detail}</p>
        </div>
    );
}

function CelluleFile({ donnees }) {
    return (
        <div className="space-y-2">
            <div className="flex items-center justify-between gap-3">
                <span className="text-xs text-amber-700">À traiter</span>
                <span className="font-semibold text-amber-800">{donnees.a_traiter}</span>
            </div>
            <div className="flex items-center justify-between gap-3">
                <span className="text-xs text-gray-500">Confirmées</span>
                <span className="font-medium text-gray-700">{donnees.traite}</span>
            </div>
        </div>
    );
}

export default function Index({
    enqueteurs,
    superviseurs,
    peutChoisirSuperviseur,
    filtres,
    totaux,
}) {
    const [form, setForm] = useState(filtres);

    const appliquerFiltres = (event) => {
        event.preventDefault();
        router.get(
            route('suivi-enqueteurs.index'),
            Object.fromEntries(
                Object.entries(form).filter(
                    ([, valeur]) => valeur !== '' && valeur !== null && valeur !== undefined,
                ),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const changerPage = (page) => {
        router.get(
            route('suivi-enqueteurs.index'),
            { ...filtres, page },
            { preserveState: true, preserveScroll: true, replace: false },
        );
    };

    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight text-gray-800">
                    Suivi des enquêteurs
                </h2>
            }
        >
            <Head title="Suivi des enquêteurs" />

            <div className="space-y-6 py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <section className="overflow-hidden rounded-2xl bg-gradient-to-br from-slate-900 via-blue-950 to-indigo-900 text-white shadow-lg">
                        <div className="flex flex-wrap items-center justify-between gap-5 p-6 sm:p-8">
                            <div>
                                <p className="text-sm font-semibold uppercase tracking-[0.16em] text-blue-200">
                                    Tableau de supervision
                                </p>
                                <h1 className="mt-2 text-2xl font-bold sm:text-3xl">
                                    État des données à traiter
                                </h1>
                                <p className="mt-2 max-w-2xl text-sm text-blue-100/80">
                                    Suivez les données en attente et traitées par enquêteur, séparées entre parcelles et réponses.
                                </p>
                            </div>
                            <Link
                                href={route('utilisateurs.index')}
                                className="rounded-lg border border-white/30 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
                            >
                                Gestion des utilisateurs
                            </Link>
                        </div>
                    </section>

                    <section className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                        <CarteTotal
                            label="Enquêteurs suivis"
                            valeur={totaux.enqueteurs}
                            detail="Selon les filtres sélectionnés"
                            couleur="text-slate-900"
                        />
                        <CarteTotal
                            label="Parcelles à traiter"
                            valeur={totaux.parcelles_a_traiter}
                            detail="Statut a_traiter"
                            couleur="text-amber-700"
                        />
                        <CarteTotal
                            label="Parcelles confirmées"
                            valeur={totaux.parcelles_traitees}
                            detail="Attribution confirmée"
                            couleur="text-blue-700"
                        />
                        <CarteTotal
                            label="Réponses à traiter"
                            valeur={totaux.reponses_a_traiter}
                            detail="Statut a_traiter"
                            couleur="text-amber-700"
                        />
                        <CarteTotal
                            label="Réponses confirmées"
                            valeur={totaux.reponses_traitees}
                            detail="Attribution confirmée"
                            couleur="text-blue-700"
                        />
                    </section>

                    <section className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm sm:p-6">
                        <form
                            onSubmit={appliquerFiltres}
                            className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4"
                        >
                            <div className={peutChoisirSuperviseur ? 'lg:col-span-2' : 'sm:col-span-2'}>
                                <label
                                    htmlFor="recherche-enqueteur"
                                    className="mb-1.5 block text-xs font-semibold text-gray-500"
                                >
                                    Rechercher un enquêteur
                                </label>
                                <input
                                    id="recherche-enqueteur"
                                    type="search"
                                    value={form.q}
                                    onChange={(event) =>
                                        setForm((precedent) => ({
                                            ...precedent,
                                            q: event.target.value,
                                        }))
                                    }
                                    placeholder="Nom, e-mail ou identifiant"
                                    className="w-full rounded-xl border-gray-200 text-sm shadow-sm focus:border-blue-600 focus:ring-blue-600/20"
                                />
                            </div>

                            {peutChoisirSuperviseur && (
                                <div>
                                    <label
                                        htmlFor="filtre-superviseur"
                                        className="mb-1.5 block text-xs font-semibold text-gray-500"
                                    >
                                        Superviseur
                                    </label>
                                    <select
                                        id="filtre-superviseur"
                                        value={form.superviseur_id}
                                        onChange={(event) =>
                                            setForm((precedent) => ({
                                                ...precedent,
                                                superviseur_id: event.target.value,
                                            }))
                                        }
                                        className="w-full rounded-xl border-gray-200 text-sm shadow-sm focus:border-blue-600 focus:ring-blue-600/20"
                                    >
                                        <option value="">Tous les superviseurs</option>
                                        {superviseurs.map((superviseur) => (
                                            <option key={superviseur.id} value={superviseur.id}>
                                                {superviseur.name} — {ROLES[superviseur.role]}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <div className="flex items-end gap-2 sm:col-span-2 lg:col-span-4">
                                <button
                                    type="submit"
                                    className="rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2"
                                >
                                    Appliquer les filtres
                                </button>
                                <Link
                                    href={route('suivi-enqueteurs.index')}
                                    className="rounded-lg border border-gray-200 px-4 py-2.5 text-sm font-semibold text-gray-600 transition hover:bg-gray-50"
                                >
                                    Réinitialiser
                                </Link>
                            </div>
                        </form>
                    </section>

                    <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 sm:px-6">
                            <div>
                                <h2 className="font-semibold text-gray-900">État par enquêteur</h2>
                                <p className="mt-1 text-xs text-gray-500">
                                    Les enquêteurs restent visibles même lorsqu’ils n’ont aucune donnée dans la file.
                                </p>
                            </div>
                            <span className="rounded-full bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700">
                                {enqueteurs.total} résultat(s)
                            </span>
                        </div>

                        <div className="overflow-x-auto">
                            <table className="min-w-[760px] w-full divide-y divide-gray-100 text-left text-sm">
                                <thead className="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                                    <tr>
                                        <th className="px-5 py-3.5">Enquêteur</th>
                                        {peutChoisirSuperviseur && (
                                            <th className="px-5 py-3.5">Superviseur</th>
                                        )}
                                        <th className="px-5 py-3.5">Parcelles</th>
                                        <th className="px-5 py-3.5">Réponses</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {enqueteurs.data.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={peutChoisirSuperviseur ? 4 : 3}
                                                className="px-6 py-16 text-center text-gray-500"
                                            >
                                                Aucun enquêteur affecté ne correspond à ces filtres.
                                            </td>
                                        </tr>
                                    ) : (
                                        enqueteurs.data.map((enqueteur) => (
                                            <tr
                                                key={enqueteur.id}
                                                className="transition hover:bg-blue-50/40"
                                            >
                                                <td className="px-5 py-4">
                                                    <Link
                                                        href={route('suivi-enqueteurs.show', enqueteur.id)}
                                                        className="font-semibold text-blue-700 hover:text-blue-900 hover:underline"
                                                    >
                                                        {enqueteur.name}
                                                    </Link>
                                                    <p className="mt-1 text-xs text-gray-500">
                                                        ID #{enqueteur.id} · {enqueteur.email}
                                                    </p>
                                                </td>
                                                {peutChoisirSuperviseur && (
                                                    <td className="px-5 py-4">
                                                        <p className="font-medium text-gray-800">
                                                            {enqueteur.superviseur?.name ?? '—'}
                                                        </p>
                                                        {enqueteur.superviseur?.role && (
                                                            <p className="mt-1 text-xs text-gray-500">
                                                                {ROLES[enqueteur.superviseur.role]}
                                                            </p>
                                                        )}
                                                    </td>
                                                )}
                                                <td className="px-5 py-4">
                                                    <CelluleFile donnees={enqueteur.donnees.parcelle} />
                                                </td>
                                                <td className="px-5 py-4">
                                                    <CelluleFile donnees={enqueteur.donnees.reponse} />
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 bg-gray-50/60 px-5 py-4 sm:px-6">
                            <p className="text-xs text-gray-500">
                                Affichage de {enqueteurs.from ?? 0} à {enqueteurs.to ?? 0} sur{' '}
                                {enqueteurs.total} enquêteur(s)
                            </p>
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    disabled={!enqueteurs.prev_page_url}
                                    onClick={() => changerPage(enqueteurs.current_page - 1)}
                                    className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    Précédent
                                </button>
                                <span className="px-2 text-xs font-medium text-gray-500">
                                    {enqueteurs.current_page} / {enqueteurs.last_page}
                                </span>
                                <button
                                    type="button"
                                    disabled={!enqueteurs.next_page_url}
                                    onClick={() => changerPage(enqueteurs.current_page + 1)}
                                    className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-600 hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    Suivant
                                </button>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
