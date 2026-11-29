# hi-refresh

FreshRSS extension. [English](#english) · [Français](#français)

## English

Refreshes your feeds **without a cron job**: while you use FreshRSS, and from a free online service such as [cron-job.org](https://cron-job.org) through a secret URL. Each feed is checked about as often as it publishes.

Made for shared hosting where cron is not available, and also useful with a real cron.

### Features

- **During your visits**: after a page has been sent, the server refreshes a few feeds in the background, so you never wait. An open FreshRSS tab is enough, as it checks for new articles every 2 minutes. Requires PHP-FPM (the page tells you if it is missing).
- **Secret URL for cron-job.org**: the settings page creates the URL and explains the four steps to set up a free job. Each call does one run and replies with a one-line result (`OK: 3 feed(s) refreshed, 12 new article(s), 4.2 s`).
- **A real cron still works**: runs made by FreshRSS’s `actualize_script.php` show up in the log too.
- **Adaptive pace per feed**: a feed is checked as often as it publishes on average, between the minimum set in FreshRSS (*Archiving → Do not refresh more than once every*) and a maximum you choose (24 h by default). Feeds with their own refresh rate keep it; muted feeds are left alone.
- **Polite**: feeds in error for longer than the maximum wait are treated as dead and checked at that rate; a site that answered `Retry-After` is not called again before the date it gave.
- **Feeds you read first**: when a run cannot do everything, the feeds whose articles you read most go first; a feed none of whose latest articles you read is checked half as often.
- **Limits per site**: rules such as `reddit.com 60` leave some seconds between two requests to a site and its subdomains. A background run waits up to 10 seconds when it has time; otherwise the feed simply goes to the next run, without being marked in error.
- **Quiet hours**: a range of hours (in your FreshRSS timezone) during which neither visits nor the URL start a refresh.
- **Bounded runs**: at most N feeds and N seconds per run (15 feeds, 25 s by default), with a lock so that two runs never overlap. The remaining feeds go to the next run.
- **Status page**: last run, last call of the URL, the last 30 runs, and every feed with its pace, last update, next check and state.
- Your other extensions (auto-tagging, etc.) run during these refreshes as usual.
- Interface in English, French, German, Spanish and Ukrainian (follows the FreshRSS language).

### Installation

1. Go to the `extensions/` folder of your FreshRSS instance.
2. Run `git clone https://github.com/hipertofu/xExtension-hi-refresh.git`, or download the archive and unzip it there as a `xExtension-hi-refresh` folder.
3. As an administrator, enable the extension (it is a *system* extension, so it can run without anyone logged in).

Settings and status are in **Configuration → Extensions → hi-refresh**.

The secret URL goes through FreshRSS’s API, so **Administration → Authentication → Allow API access** must be on. The URL gives access to no article: it only starts refreshes. Change it from the settings page if it leaks.

### With cron-job.org

1. Create a free account on [cron-job.org](https://cron-job.org).
2. Click **Create cronjob** and paste the URL from the settings page.
3. Choose **Every 5 minutes** (every 15 minutes is often enough).
4. Save. The line “Last call of the URL” on the settings page then confirms it works.

Tested with FreshRSS 1.30.4 (PHP 8.1+).

### Credits

The adaptive pace follows the idea of [FreshRSS-AutoTTL](https://github.com/mgnsk/FreshRSS-AutoTTL). Refreshing during visits was inspired by [Auto Refresh](https://github.com/Eisa01/FreshRSS---Auto-Refresh-Extension) and [SilentRefresh](https://github.com/featurecreep-cron/freshrss-extensions/tree/main/xExtension-SilentRefresh), and the site rules by [Site Rate Limits](https://github.com/shcheglovnd/FreshRSS-xExtension-SiteRateLimits). No code was copied.

## Français

Met à jour tes flux **sans tâche cron** : pendant que tu utilises FreshRSS, et depuis un service en ligne gratuit comme [cron-job.org](https://cron-job.org) via une URL secrète. Chaque flux est vérifié à peu près aussi souvent qu’il publie.

Pensée pour les hébergements mutualisés sans cron, utile aussi avec un vrai cron.

### Fonctionnalités

- **Pendant tes visites** : après avoir envoyé une page, le serveur met à jour quelques flux en arrière-plan, tu n’attends jamais. Un onglet FreshRSS ouvert suffit, car il vérifie les nouveaux articles toutes les 2 minutes. Nécessite PHP-FPM (la page te prévient s’il manque).
- **URL secrète pour cron-job.org** : la page de réglages crée l’URL et explique les quatre étapes pour créer une tâche gratuite. Chaque appel fait un passage et répond par une ligne de résultat (`OK: 3 feed(s) refreshed, 12 new article(s), 4.2 s`).
- **Un vrai cron marche toujours** : les passages faits par `actualize_script.php` de FreshRSS apparaissent aussi dans le journal.
- **Rythme adapté à chaque flux** : un flux est vérifié aussi souvent qu’il publie en moyenne, entre le minimum réglé dans FreshRSS (*Archivage → Ne pas actualiser plus d’une fois par*) et un maximum que tu choisis (24 h par défaut). Les flux qui ont leur propre fréquence la gardent ; les flux en sourdine sont laissés tranquilles.
- **Poli** : un flux en erreur depuis plus longtemps que l’attente maximale est considéré comme mort et vérifié à ce rythme ; un site qui a répondu `Retry-After` n’est pas rappelé avant la date indiquée.
- **Priorité aux flux que tu lis** : quand un passage ne peut pas tout faire, les flux dont tu lis le plus d’articles passent en premier ; un flux dont tu n’as lu aucun des derniers articles est vérifié deux fois moins souvent.
- **Limites par site** : des règles comme `reddit.com 60` laissent quelques secondes entre deux requêtes vers un site et ses sous-domaines. Un passage en arrière-plan attend jusqu’à 10 secondes s’il a le temps ; sinon le flux passe simplement au passage suivant, sans être mis en erreur.
- **Heures creuses** : une plage horaire (dans le fuseau de FreshRSS) pendant laquelle ni les visites ni l’URL ne lancent de mise à jour.
- **Passages bornés** : au plus N flux et N secondes par passage (15 flux, 25 s par défaut), avec un verrou pour que deux passages ne se chevauchent jamais. Les flux restants passent au suivant.
- **Page d’état** : dernier passage, dernier appel de l’URL, les 30 derniers passages, et chaque flux avec son rythme, sa dernière mise à jour, sa prochaine vérification et son état.
- Tes autres extensions (étiquetage automatique, etc.) tournent normalement pendant ces mises à jour.
- Interface en anglais, français, allemand, espagnol et ukrainien (suit la langue de FreshRSS).

### Installation

1. Va dans le dossier `extensions/` de ton instance FreshRSS.
2. Lance `git clone https://github.com/hipertofu/xExtension-hi-refresh.git`, ou télécharge l’archive et décompresse-la dans un dossier `xExtension-hi-refresh`.
3. En administrateur, active l’extension (c’est une extension *système*, pour pouvoir tourner sans que personne ne soit connecté).

Les réglages et l’état sont dans **Configuration → Extensions → hi-refresh**.

L’URL secrète passe par l’API de FreshRSS : **Administration → Authentification → Autoriser l’accès par API** doit être coché. L’URL ne donne accès à aucun article, elle lance seulement des mises à jour. Change-la depuis la page de réglages si elle a fuité.

### Avec cron-job.org

1. Crée un compte gratuit sur [cron-job.org](https://cron-job.org).
2. Clique sur **Create cronjob** et colle l’URL de la page de réglages.
3. Choisis **Every 5 minutes** (toutes les 15 minutes suffisent souvent).
4. Enregistre. La ligne « Dernier appel de l’URL » de la page de réglages confirme ensuite que ça marche.

Testé avec FreshRSS 1.30.4 (PHP 8.1+).

### Crédits

Le rythme adapté reprend l’idée de [FreshRSS-AutoTTL](https://github.com/mgnsk/FreshRSS-AutoTTL). La mise à jour pendant les visites s’inspire d’[Auto Refresh](https://github.com/Eisa01/FreshRSS---Auto-Refresh-Extension) et de [SilentRefresh](https://github.com/featurecreep-cron/freshrss-extensions/tree/main/xExtension-SilentRefresh), et les règles par site de [Site Rate Limits](https://github.com/shcheglovnd/FreshRSS-xExtension-SiteRateLimits). Aucun code n’a été copié.

## License / Licence

[AGPL-3.0](LICENSE), like FreshRSS.
