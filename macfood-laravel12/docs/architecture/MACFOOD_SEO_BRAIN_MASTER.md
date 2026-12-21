# MacFood SEO Brain — архітектурна специфікація

## 1. Document control

| Параметр | Значення |
|---|---|
| Документ | `macfood-laravel12/docs/architecture/MACFOOD_SEO_BRAIN_MASTER.md` |
| Версія | 2.0 |
| Дата | 2026-12-21 |
| Попередня версія | 1.0 від 2026-12-21, SHA-256 `2c8cff4e36fbbbf3fb4eb4a3dc4cb7aead8f8a920c2cb9f37bd6fa50f6635ab7` |
| Призначення | Контрольне джерело архітектурних рішень SEO Brain для наступних етапів |
| Статус документа | Архітектурна специфікація. **Не є дозволом на реалізацію.** Кожен етап реалізації потребує окремого прямого дозволу власника |
| Контрольна точка реалізації | E2.1, коміт `bcc11d30517779c443a7f0499bbb9575228ef3e6` |
| Метод перевірки поточного стану | Читання міграцій, моделей, сервісів, команд, конфігурації й тестів у робочому дереві. Вміст 26 файлів E2.1 звірено за SHA-256 зі списком, яким перевірено коміт `bcc11d3`. Для цього документа Git, БД і тести не запускалися |

### 1.1. Статуси

| Статус | Значення |
|---|---|
| `IMPLEMENTED` | Підтверджено кодом, міграціями і/або тестами на контрольній точці |
| `PARTIALLY IMPLEMENTED` | Частина функціональності існує; повна вимога не виконана, межу названо |
| `APPROVED ARCHITECTURE` | Рішення погоджене власником; реалізації немає або вона не підтверджена |
| `UNRESOLVED` | Відкрите питання; має причину, ризик і умову закриття (розд. 15) |

Додаткові позначки:
- `PROPOSED` — назва таблиці, поля чи типу, яких **немає** в схемі; назва не остаточна, доки її не закріплено в контракті C0.
- `NOT VERIFIED` — твердження про зовнішній світ (API, квоти, версії рушіїв), не перевірене інструментально.
- `MIGRATION BLOCKER` — без вирішення цього пункту відповідну міграцію виконувати заборонено.

### 1.2. Головне джерело для кожного рішення

Рішення D-1…D-16 повністю сформульовані **лише в розд. 14**. Інші розділи посилаються на них (`→ D-n`) і не дублюють їх змісту.

---

## 2. Executive architecture summary

- **SEO Brain** — одне ядро, сім спеціалізованих модулів (сенсорів), одна черга рекомендацій, один процес затвердження людиною і один шар перевірки результату.
- **На контрольній точці реалізовано лише фундамент технічного каналу:**
  - E1 — локальний технічний аудит;
  - E2.1 — черга рекомендацій для каналу `seo_audit` із журналом подій, ручними переходами статусів і вузькою технічною перевіркою виправлень.
- **E2.1 не є автономним SEO Brain.** Він:
  - не має інших каналів, реєстру сенсорів, реєстру ідентичностей, оцінок впливу чи вимірювання результату;
  - не інтегрований з Google Search Console;
  - нічого не змінює на сайті.
- **Затверджена цільова архітектура:**
  - загальний реєстр запусків сенсорів `seo_sensor_runs` (→ D-1);
  - MariaDB без окремої графової БД (→ D-2);
  - трирівнева ідентичність об'єктів (→ D-3);
  - один активний слот на проблему об'єкта (→ D-4);
  - окреме зберігання прогнозу і факту (→ D-6);
  - GSC через сервісний акаунт лише для читання (→ D-9);
  - окремі мовні домени (→ D-15).
- **Перед будь-яким новим сенсором** потрібен етап **C0** — закріплення контрактів і сумісна міграція схеми (розд. 16).

---

## 3. Архітектурні принципи, гарантії та обмеження

### 3.1. Гарантії

Кожна гарантія діє для всіх етапів. Статус показує, що вже забезпечено кодом.

| № | Гарантія | Статус на контрольній точці |
|---|---|---|
| G-1 | **Fail-closed.** Невизначеність, неповний запуск, ліміт або помилка джерела дають `NOT_VERIFIED`, а не «пройдено» | `IMPLEMENTED` для E1/E2.1 (ліміт 200, неповні прогони, сторінкові проблеми) |
| G-2 | **Людина затверджує** будь-яку зміну сайту; система лише пропонує | `IMPLEMENTED`: E2.1 нічого не змінює на сайті; автоматичного затвердження немає |
| G-3 | **Немає автоматичної публікації** контенту | `IMPLEMENTED`: жоден модуль не публікує |
| G-4 | **Немає вигаданих фактів рецептів**: інгредієнти, кількості, температури, час, порції, харчова цінність, походження, автор, права | `APPROVED ARCHITECTURE`. E1/E2.1 текстів не генерують, тож правило поки не має об'єкта застосування |
| G-5 | **Provenance зберігається**: канал, джерело, запуск, дата, версія алгоритму | `PARTIALLY IMPLEMENTED`: `evidence` в E2.1 має канал, `audit_run_id`, `issue_ids`, версію |
| G-6 | **Факти, припущення і пропозиції AI розділені** (мітки в 3.2) | `APPROVED ARCHITECTURE` |
| G-7 | **Лише додавання** для доказів і подій там, де це передбачено | `PARTIALLY IMPLEMENTED`. `seo_recommendation_events` — лише додавання на рівні застосунку. Рядки `seo_audit_issues` видаляються каскадно разом зі своїм прогоном E1, якщо на прогін не посилається жодна рекомендація чи подія (інакше видалення блокує `restrictOnDelete`). Рівень БД — `UNRESOLVED` (→ D-10) |
| G-8 | **Прогноз відокремлено від виміру** | `APPROVED ARCHITECTURE` (→ D-6) |
| G-9 | **Немає автоматичного зниження пріоритету** без визначеного правила | `IMPLEMENTED` у тому сенсі, що `priority` у E2.1 незмінний. Правила зміни пріоритету — `UNRESOLVED` (→ D-8) |
| G-10 | **Немає автоматичного переписування історичних даних**: докази, рекомендації, події; backfill не вигадує відповідностей | `PARTIALLY IMPLEMENTED`: незмінні поля E2.1 захищено в застосунку (→ D-10); правило backfill — `APPROVED ARCHITECTURE` (→ D-1) |
| G-11 | **$0 за замовчуванням.** Платне джерело — лише за окремим дозволом і ніколи не як критична залежність ядра | `IMPLEMENTED` для E1/E2.1: без зовнішніх запитів і AI |

### 3.2. Мітки фактів

| Мітка | Значення |
|---|---|
| `STATED` | Прямо записано в первинному джерелі (документ, рядок БД, відповідь API) |
| `UNRESOLVED` | Джерела суперечать або значення неоднозначне |
| `NOT_PROVIDED` | Джерело цього не містить |
| `AI_PROPOSAL` | Пропозиція моделі чи алгоритму; ніколи не стає фактом без рішення людини |
| `NOT_VERIFIED` | Перевірку не виконано або вона не могла завершитися |

Мітку `UNRESOLVED` для факту не слід плутати зі статусом рішення `UNRESOLVED` (розд. 1.1): контекст завжди вказується.

### 3.3. Обмеження

- MariaDB 10.11 як цільова БД; SQLite — для тестів. Обидві мають підтримуватися кожною міграцією.
- Laravel 12 / PHP 8.3, наявна структура `app/Seo/*`.
- Публічний сайт, `PublicationGate`, маршрути, рецепти й архів змінює лише людина за окремим дозволом.

---

## 4. Поточний технічний стан E2.1 (контрольна точка `bcc11d3`)

### 4.1. E1 — технічний аудит — `IMPLEMENTED`

- **Команда:** `seo:audit {--output=} {--max-pages=} {--fail-on-critical}`; вимкнена за замовчуванням (`seo_ai.audit.enabled`, env `SEO_AI_AUDIT_ENABLED`). Без зовнішніх запитів і AI; сторінки рендеряться через HTTP-ядро застосунку.
- **`seo_audit_runs`:** `id, status, algorithm_version, started_at, finished_at, pages_checked, records_checked, critical_count, warning_count, info_count, not_verified_count, options (json), error, timestamps`.
- **`seo_audit_issues`:** `id, seo_audit_run_id (FK → seo_audit_runs, cascadeOnDelete), check_group, check_code, severity, subject_type, subject_key (512), description, recommendation, details (json), created_at`.
- **Рівні серйозності:** `critical`, `warning`, `info`, `not_verified`.
- **Групи перевірок:** `indexing`, `robots_sitemap`, `meta`, `structured_data`, `duplicates`.
- **Значення `subject_type`:** `url`, `sitemap`, `recipe`, `archive_recipe`, `summary`, `check_code`.
- **Ліміти:** `max_pages = 5000`, `hidden_probe_limit = 50`, `max_issues_per_code = 200` (надлишок зводиться в один запис `summary`).
- **`ReadOnlyGuard`:** під час аудиту дозволено лише читання і запис у `seo_*`.
- **Дублікати:** рівні L0–L1. L2 немає (код `near_duplicates_not_checked`).
- **Не реалізовано:** внутрішні посилання (`<a href>` не витягуються), посторінкові знімки, `hreflang`, вимір швидкості й доступності.
- **Тести:** `tests/Feature/E1` (45 методів), `tests/Unit/E1` (9).

### 4.2. E2.1 — SEO Intelligence Core для каналу `seo_audit` — `IMPLEMENTED` з обмеженнями

**Таблиці** (міграція `2026_12_23_000100_create_seo_intel_tables.php`):

| Таблиця | Поля | Обмеження |
|---|---|---|
| `seo_intel_runs` | `id, status, algorithm_version, source_channel, audit_run_id, created_count, seen_count, regression_count, verified_count, skipped_count, not_verified (json), error, started_at, finished_at, timestamps` | `audit_run_id` NOT NULL, FK → `seo_audit_runs`, `restrictOnDelete` |
| `seo_recommendations` | `id, source_channel, rule_code, rule_version, priority, confidence, status, check_group, check_code, severity, subject_type, subject_key (512), issue_key, dedupe_key, open_key, evidence (json), evidence_hash, problem, proposed_action, first_audit_run_id, last_seen_audit_run_id, intel_run_id, previous_recommendation_id, verification, verified_audit_run_id, reviewed_by/at, decided_by/at, done_by/at, timestamps` | `open_key` nullable + UNIQUE. NOT NULL і FK `restrictOnDelete`: `first_audit_run_id`, `last_seen_audit_run_id`, `intel_run_id`. Nullable FK `restrictOnDelete`: `previous_recommendation_id` (на себе), `verified_audit_run_id` |
| `seo_recommendation_events` | `id, recommendation_id, event, from_status, to_status, actor, audit_run_id, intel_run_id, note, meta (json), created_at` | `recommendation_id` NOT NULL FK `restrictOnDelete`; `audit_run_id` і `intel_run_id` nullable FK `restrictOnDelete`; `updated_at` немає |

Разом 9 FK, усі з `restrictOnDelete`: 1 у `seo_intel_runs`, 5 у `seo_recommendations`, 3 у `seo_recommendation_events`.

**Логіка й захист:**

| Елемент | Фактична поведінка |
|---|---|
| Ключі | `issue_key = sha256(group ␟ code ␟ severity ␟ subject_type ␟ subject_key)`; `dedupe_key = sha256(rule_code ␟ group ␟ code ␟ severity ␟ subject_type ␟ subject_key)`; `open_key = dedupe_key`, поки рекомендація відкрита, і `NULL` після `DONE`/`REJECTED` |
| Правила | critical → `e1_critical`/P1; warning → `e1_warning`/P2; повернення після `DONE` → `regression_after_done`/P1. `info` і `not_verified` рекомендацій не дають |
| Вхід | Лише завершені прогони E1 сумісної версії (`compatible_audit_versions = ['e1.1']`), не старіші за вже проаналізовані |
| Повторне виявлення | Подія `seen` і `last_seen_audit_run_id`, що рухається лише вперед. Дубль за зайнятим `open_key` не створюється (виправлення F1, F7) |
| `REJECTED` | Не відкривається повторно, якщо `evidence_hash` незмінний |
| Незмінність | Модель `SeoRecommendation`: список `IMMUTABLE` (включно з `evidence`, `evidence_hash`, `priority`, ключами); видалення заборонене. `SeoRecommendationEvent`: оновлення й видалення заборонені. Тригерів у БД немає |
| `IntelWriteGuard` | Спершу застосовує `ReadOnlyGuard` без змін. Далі дозволяє лише `INSERT … VALUES (?…)` у 3 таблиці E2 і `UPDATE … WHERE id = ?` для дозволених стовпців. Відмовляє в `DELETE`, `REPLACE`, upsert, `INSERT … SELECT`, літералах. Має режим «лише читання». Стежить лише за з'єднанням за замовчуванням (F5). Під час аналізу діє `Http::preventStrayRequests` |
| Перевірка виправлення | `FixVerifier` підтверджує лише 5 глобальних кодів `robots_*` з білого списку конфігурації, за повного сумісного прогону, що стартував після `DONE`. Сторінковий рівень — завжди `not_verified` (`page_level_requires_e1_2`) |
| Workflow | `NEW → REVIEWED → APPROVED → DONE`; `REJECTED` з будь-якого відкритого стану; блокування рядка; подія `transition`. `--by` — мітка оператора (`authenticated: false`), не автентифікація |
| Команди | `seo:intel:analyze {--audit=} {--dry-run}`, `seo:intel:compare {from} {to} {--output=} {--limit=50}`, `seo:recommendations {--id=} {--status=} {--rule=} {--limit=50}`, `seo:recommendations:transition {id} {status} {--by=} {--note=}`. Усі вимкнені за замовчуванням (`seo_ai.intel.enabled`) |
| Канали | Записується лише `seo_audit`. `FUTURE_CHANNELS = ['search', 'social_trend', 'content_repurpose']` — константа з коментарем «Reserved for later stages … not used in E2.1»; жоден код їх не записує (→ D-5) |
| Тести | `tests/Feature/E2` (40 методів), `tests/Unit/E2` (5 методів з наборами даних). На момент приймання (21.12): SQLite — 400 пройшли + 1 пропущено (тест лише для MariaDB); MariaDB 10.11.14 — 3 × 401 пройшли. Після цього не перезапускалися |

**Відомі обмеження, прийняті власником і перенесені в E2.2.** #10, MINOR-1 і MINOR-2 за D-4 закриває Problem Slot, який вводиться в C0; порядок погоджує власник (U-4).

| Код | Суть |
|---|---|
| N4 | Немає глобального блокування запуску аналізу; конфлікт двох запусків провалює весь запуск |
| N5 | `RunComparator` не враховує `indexing \| hidden_records_not_probed` |
| #4 | Незмінність лише в застосунку |
| #9 | `decided_*` перезаписується при `APPROVED → REJECTED` |
| #10 | Для одного об'єкта можуть бути відкриті `e1_warning` і `regression_after_done` |
| MINOR-1 | Стара відкрита рекомендація не отримує `seen`, поки існує новіша відкрита з тим самим `issue_key` |
| MINOR-2 | Повернення після `DONE` через відхилену регресію дає P2 замість P1 |
| F2 | У тесті міграцій E1 немає `try/finally` |
| F3 | Аудит, що стартував у ту саму секунду, що й `DONE`, дає `NOT_VERIFIED` (безпечний бік) |
| F4 | `--output` приймає будь-який шлях (лише новий файл) |
| F5 | Guard стежить лише за з'єднанням за замовчуванням |
| F6 | Тест E1 не рахує FK після відновлення |

### 4.3. Розрив між контрольною точкою і цільовою архітектурою

| № | Факт | Наслідок | Рішення |
|---|---|---|---|
| R-1 | `first_audit_run_id`, `last_seen_audit_run_id`, `intel_run_id` — NOT NULL | Неможливо записати рекомендацію від каналу без прогону E1 | → D-1 |
| R-2 | `subject_key` переважно URL | Зміна slug дає новий об'єкт | → D-3 |
| R-3 | `open_key` залежить від `rule_code` і `severity` | Зміна серйозності чи правила відкриває нову рекомендацію для тієї самої проблеми (#10, MINOR-1, MINOR-2) | → D-4 |
| R-4 | Немає Expected Impact, Effort, Outcome; `confidence` має одне значення | Неповна модель пріоритетів | → D-6, D-8 |
| R-5 | Мовних ідентичностей немає; `recipes.locale` (за замовчуванням `en`); у `archive_recipes` мовного поля немає; маршрути одномовні | Немає основи для International SEO | → D-15 |

---

## 5. Цільова архітектура SEO Brain

```mermaid
flowchart TB
    subgraph MOD["Сім модулів-сенсорів"]
        M1["1 Technical<br/>E1 IMPLEMENTED"]
        M2["2 Content"]
        M3["3 Performance (GSC)"]
        M4["4 Research"]
        M5["5 Competitor"]
        M6["6 International"]
        M7["7 Marketing"]
    end

    subgraph CORE["Shared Core"]
        SR["Sensor Registry<br/>seo_sensor_runs PROPOSED (D-1)"]
        OBS["Таблиці спостережень модулів<br/>seo_audit_* IMPLEMENTED, інші PROPOSED"]
        ID["Subject Identity<br/>seo_subject_registry PROPOSED (D-3)"]
        PIPE["Recommendation Pipeline<br/>RecommendationCandidate PROPOSED"]
        Q["Recommendation Queue<br/>seo_recommendations IMPLEMENTED<br/>(лише seo_audit)"]
        EV["Events<br/>seo_recommendation_events IMPLEMENTED"]
        VO["Verification / Outcome<br/>FixVerifier PARTIALLY, outcomes PROPOSED"]
        WG["IntelWriteGuard IMPLEMENTED (3 таблиці)"]
    end

    H["Людина: REVIEWED / APPROVED / DONE / REJECTED"]
    SITE["Публічний сайт: змінює лише людина"]

    M1 & M2 & M3 & M4 & M5 & M6 --> SR
    M1 & M2 & M3 & M4 & M5 & M6 --> OBS
    OBS --> PIPE
    SR --> PIPE
    ID --> PIPE
    PIPE -->|"лише Core, через IntelWriteGuard"| Q
    Q --> EV
    Q --> H
    H --> EV
    H -->|ручне впровадження| SITE
    SITE -->|наступні запуски сенсорів| VO
    VO --> EV
    M7 -. "читає Queue, Identity, Outcome" .-> Q
    M7 -->|кандидати marketing_plan| PIPE
    WG -. обмежує .- Q
```

**Межі відповідальності:**
- **Модуль**:
  - реєструє свій запуск у Sensor Registry;
  - пише первинні дані лише у власні таблиці спостережень;
  - формує `RecommendationCandidate`;
  - не читає й не пише таблиці інших модулів напряму.
- **Core**:
  - ідентифікація об'єктів;
  - Problem Slot і дедуплікація;
  - запис у чергу та історію;
  - перевірка результату.
- **Людина**: рішення і впровадження.

---

## 6. Сім модулів і їх взаємодія

Усі модулі взаємодіють лише через спільні компоненти Core:
- Subject Identity;
- Sensor Registry;
- Evidence/Provenance;
- `RecommendationCandidate`;
- Recommendation Queue;
- Approval Workflow;
- Verification/Outcome.

Канал модуля — значення `source_channel`, яке також є значенням `sensor_channel` його запусків (→ D-1). Назви нових каналів — `PROPOSED` (→ D-5).

| № | Модуль | Канал | Статус | Що робить | Чого не робить |
|---|---|---|---|---|---|
| 1 | Technical SEO AI | `seo_audit` (`IMPLEMENTED`) | E1 `IMPLEMENTED`; E1.2 `APPROVED ARCHITECTURE` (етап) | Індексація проти гейта, robots, sitemap, meta, canonical, JSON-LD, помилки, дублікати L0–L1. E1.2: внутрішні посилання, посторінкові знімки, відповідність URL ↔ об'єкт, сторінкова перевірка виправлень. Швидкість і доступність → D-11 | Не змінює шаблони, маршрути, canonical |
| 2 | Content SEO AI | `content_quality` (`PROPOSED`) | `APPROVED ARCHITECTURE` (L2 → D-12) | Повнота структури, кластери, дублікати, прогалини | Не генерує й не доповнює факти рецептів (G-4); L2 не є доказом |
| 3 | SEO Performance AI | `gsc_performance` (`PROPOSED`) | `APPROVED ARCHITECTURE` (→ D-9); **не інтегровано** | Покази, кліки, CTR, позиції; динаміка; Observed Outcome | Не приписує причинності |
| 4 | SEO Research AI | `keyword_research` (`PROPOSED`) | Джерела `UNRESOLVED` (→ D-13) | Попит, наміри, сезонність | Не вважає джерела безкоштовними без перевірки |
| 5 | Competitor AI | `competitor_gap` (`PROPOSED`) | Правила `APPROVED ARCHITECTURE` (→ D-14) | Структура, теми, прогалини покриття | Не копіює контент; не обходить заборони |
| 6 | International SEO AI | `intl_seo` (`PROPOSED`) | `APPROVED ARCHITECTURE` (→ D-15) | Мовні варіанти, `hreflang`, взаємні посилання, змішані сторінки | Не перекладає автоматично; не фіксує список мов |
| 7 | SEO Marketing AI | `marketing_plan` (`PROPOSED`); соцмережі — `social_trend` (зарезервовано в E2.1) | `APPROVED ARCHITECTURE` (як споживач ядра) | Контент-план, кампанії, календар на основі черги й результатів | Не має власної черги; не публікує; 196 демонстраційних рецептів — не матеріал для публікації (DEC-02) |

---

## 7. Shared Core: Sensor Registry і Recommendation Pipeline

### 7.1. Sensor Registry — `APPROVED ARCHITECTURE` (→ D-1)

**`seo_sensor_runs` (`PROPOSED`), склад полів:**
- `id`;
- `sensor_channel` — дорівнює `source_channel` рекомендацій, що з нього виходять;
- `sensor_code` і `algorithm_version`;
- `status`: `running` / `completed` / `failed`;
- `started_at`, `finished_at`;
- `params` (json);
- `coverage` (json) — сигнали повноти: ліміти, пропуски, `not_verified`;
- `error`;
- `timestamps`.

**Режим лише додавання:**
- рядки не видаляються (`DELETE` заборонено);
- змінюються лише поля завершення, одним переходом `running → completed | failed`, як у наявному `seo_intel_runs`.

**Генерація рекомендацій** — лише з `completed`. Запуск `running` або `failed` дає не рекомендації, а записи `NOT_VERIFIED` у звіті запуску.

### 7.2. Recommendation Pipeline

```mermaid
flowchart LR
    A["Модуль: запуск<br/>seo_sensor_runs"] --> B["Спостереження<br/>(таблиця модуля)"]
    B --> C["RecommendationCandidate<br/>PROPOSED"]
    C --> D{"Core: запуск completed?<br/>канал = sensor_channel?<br/>ідентичність відома?"}
    D -- ні --> N["NOT_VERIFIED у звіті запуску"]
    D -- так --> E{"Problem Slot<br/>зайнятий? (D-4)"}
    E -- так --> F["Оновлення активної:<br/>подія seen, last_seen_*,<br/>нова версія доказу"]
    E -- ні --> G{"Остання в слоті REJECTED<br/>і стан не погіршився? (D-4)"}
    G -- так --> S["Пропуск з причиною"]
    G -- ні --> H["Нова рекомендація NEW<br/>+ подія created"]
```

**`RecommendationCandidate` (`PROPOSED`):**
- `source_channel`, `sensor_run_id`;
- `subject_level`, `subject_key` (→ D-3);
- `problem_code` (→ D-4);
- `severity`, `rule_code`, `rule_version`;
- посилання на первинні спостереження, `evidence_hash`, `condition_fingerprint` (→ D-4);
- `problem`, `proposed_action`;
- необов'язкові оцінки Expected Impact / Confidence / Effort, зокрема значення `INSUFFICIENT_DATA` (→ D-6).

**Правило запису:** у чергу пише лише Core через `IntelWriteGuard` (→ D-1). Модуль не має права на запис у `seo_recommendations` і `seo_recommendation_events`.

### 7.3. Сумісність із E2.1

Перехід на pipeline не змінює логіку наявних рядків E2.1. Наявний `IntelAnalyzer` у C0 стає адаптером каналу `seo_audit`, що формує кандидатів. Порядок міграції ключів — у D-4 і розд. 11.

---

## 8. Subject Identity та Problem Slot

**Subject Identity** — `APPROVED ARCHITECTURE` (→ D-3). Три рівні й нормалізація URL визначені в D-3.

**`seo_subject_registry` (`PROPOSED`):**
- вузли: сутність, мовний варіант, сторінка;
- зв'язки: сторінка → варіант → сутність, з `source_channel`, запуском і датами дії.

Правила:
- запис зв'язку — лише за підтвердженого відношення (наприклад, маршрут і первинний ключ БД, з якого сторінку зрендерено);
- невідомий зв'язок залишається відсутнім, а не вгаданим;
- наявні `subject_key` E2.1 не переписуються.

**Problem Slot** — `APPROVED ARCHITECTURE`, реалізація індексу `UNRESOLVED` (→ D-4).

```mermaid
stateDiagram-v2
    state "Слот вільний" as Free
    state "Слот зайнятий (NEW / REVIEWED / APPROVED)" as Busy
    [*] --> Free
    Free --> Busy: кандидат без активної рекомендації
    Busy --> Busy: повторне виявлення = seen + нова версія доказу
    Busy --> Free: DONE або REJECTED звільняє слот
    Free --> Free: REJECTED без погіршення = пропуск (D-4)
```

---

## 9. Evidence, Provenance, Confidence, Impact та Outcome

**Докази (→ D-6, G-5, G-7):**
1. Первинне спостереження ніколи не оновлюється. Змінився стан → новий запис з новою датою, запуском і хешем.
2. `evidence_hash` рахується від канонічного вмісту без службових id. Для каналу `seo_audit` це `IMPLEMENTED` (`Finding::evidenceHash()`).
3. Provenance кожного запису: `source_channel`, запуск сенсора, джерело, дата отримання, версія алгоритму, мітка факту (3.2).
4. Інтерпретації (оцінки, кластери, тексти AI) — окремі записи з посиланням на доказ і міткою `AI_PROPOSAL`, доки людина не вирішить інакше.

**Оцінки й результат — `APPROVED ARCHITECTURE` (→ D-6); ваги — `UNRESOLVED` (→ D-8):**

| Величина | Природа | Де зберігається | Допустиме значення без даних |
|---|---|---|---|
| Expected Impact | Прогноз або гіпотеза | `seo_recommendation_assessments` (`PROPOSED`, версії лише додаються) | `INSUFFICIENT_DATA` |
| Confidence | Якість доказу | Там само. Наявне поле `confidence` E2.1 = `confirmed` — початкове значення | `INSUFFICIENT_DATA` |
| Effort | Оцінка трудомісткості | Там само | `UNKNOWN` |
| Priority | P1 / P2 / P3 | Поле `priority` (`IMPLEMENTED` для P1/P2, незмінне) | Задається правилом каналу; P3 `PROPOSED` |
| Observed Outcome | Вимір після `DONE` | `seo_recommendation_outcomes` (`PROPOSED`, лише додавання) | `INSUFFICIENT_DATA` |

Прогноз ніколи не подається як гарантоване зростання трафіку, кліків, показів чи позицій. Наступна оцінка додається новою версією і не переписує попередньої.

---

## 10. Security, permissions, credentials та API boundaries

| Тема | Правило | Статус |
|---|---|---|
| Межі запису | Модуль пише лише у свої таблиці; Core — у чергу й історію; дозволи задає явний білий список таблиць і стовпців `IntelWriteGuard`. Нова таблиця потрапляє в список лише разом із тестами відмов | `IMPLEMENTED` для 3 таблиць E2; розширення — `APPROVED ARCHITECTURE` (→ D-1) |
| `ReadOnlyGuard` | Не послаблюється | `IMPLEMENTED` |
| Мережа | Аналіз — без зовнішніх HTTP. Сенсор із зовнішнім доступом отримує дозвіл лише на свій хост, у своєму запуску, з журналом запитів | `IMPLEMENTED` (блок для аналізу); дозволи сенсорів — `APPROVED ARCHITECTURE` |
| Ролі | `--by` не є автентифікацією; реальні ролі й серверні перевірки — до багатокористувацького процесу | → D-7 |
| Секрети | Лише поза Git, поза резервними архівами коду, поза `public/`; ніколи в БД, звітах чи пам'яті проєкту | `APPROVED ARCHITECTURE` (→ D-9) |
| GSC | Сервісний акаунт, `webmasters.readonly`, вимкнено за замовчуванням | → D-9; **не інтегровано** |
| Платні джерела | Лише за окремим дозволом. Обов'язкова картка: обґрунтування, прогноз витрат, ліміти, облік, вимикач, fallback, тест роботи ядра без джерела | `APPROVED ARCHITECTURE` (G-11) |
| Конкуренти | → D-14 | `APPROVED ARCHITECTURE` |
| Заборонено автономно | Редагування рецептів; зміна метаданих, URL-маршрутів, canonical, `PublicationGate`; публікація; зміна правового статусу джерел; масове впровадження рекомендацій | `APPROVED ARCHITECTURE` (G-2, G-3) |

---

## 11. Data integrity, concurrency, database compatibility

| Тема | Поточний стан | Ціль |
|---|---|---|
| FK | 9 FK `restrictOnDelete` (4.2) | Нові FK — також `restrictOnDelete`. Legacy-поля D-1 стають nullable **зі збереженням** FK і `restrictOnDelete` |
| Унікальність активного слота | `open_key` nullable + UNIQUE. На контрольній точці тести, де кілька рядків мають `open_key = NULL`, а один — значення (наприклад, `test_a_second_regression_is_not_opened_while_one_with_the_same_key_is_open`), пройшли на SQLite і на MariaDB 10.11.14. Версію SQLite, з якою зібрано PHP, не зафіксовано (`NOT VERIFIED`) | Конкретна реалізація для D-4 — `UNRESOLVED` до перевірки в реальних версіях обох рушіїв, включно з конкурентною вставкою |
| Конкурентність | Дубль активного ключа відхиляє БД, але це провалює весь запуск (N4) | Унікальність гарантує БД; Core обробляє конфлікт для окремого кандидата (повторне читання слота), не провалюючи запуск. Механізм — `UNRESOLVED` (етап E2.2 / C0) |
| Незмінність | Лише рівень застосунку | → D-10 |
| Відповідність `sensor_channel = source_channel` | — | Перевірка в Core і `IntelWriteGuard` — `APPROVED ARCHITECTURE`. Обмеження на рівні БД (складений FK або CHECK) — `UNRESOLVED`, перевірити в C0 |
| Обов'язковість `first_sensor_run_id` / `last_seen_sensor_run_id` для нових рядків | — | На рівні БД стовпці мусять бути nullable, бо legacy-рядки не мають відповідності (→ D-1). Обов'язковість для нових рядків — у Core і guard. Механізм на рівні БД — `UNRESOLVED` |
| Зміна NOT NULL → nullable для FK-стовпців | — | Поведінку міграції в MariaDB 10.11 і в SQLite (перебудова таблиці Laravel) перевірити на тимчасовій БД: `up → down → up`, збереження рядків і FK. До перевірки — `MIGRATION BLOCKER` |
| SQLite FK | `config/database.php`: `foreign_key_constraints = env('DB_FOREIGN_KEYS', true)` | Тести FK мають працювати з увімкненою опцією |

---

## 12. Human approval workflow і closed-loop verification

**Життєвий цикл** — `IMPLEMENTED` для `seo_audit`. Цільова архітектура його не змінює.

```mermaid
stateDiagram-v2
    [*] --> NEW: створює лише Core
    NEW --> REVIEWED: людина
    NEW --> REJECTED: людина
    REVIEWED --> APPROVED: людина
    REVIEWED --> REJECTED: людина
    APPROVED --> DONE: людина після ручного впровадження
    APPROVED --> REJECTED: людина
    DONE --> [*]
    REJECTED --> [*]
```

`DONE` і `REJECTED` — кінцеві стани, вони звільняють Problem Slot (→ D-4). Перевірка результату — окрема вісь (`verification`, події, outcomes), а не новий стан.

**Замкнений цикл:**

| Крок | Статус |
|---|---|
| 1. Виявлення → 2. Рекомендація → 3–4. Перегляд і затвердження людиною → 5. Ручне впровадження → 6. `DONE` | `IMPLEMENTED` для `seo_audit` |
| 7. Технічна перевірка: лише за повного сумісного запуску, що стартував після `DONE` | `PARTIALLY IMPLEMENTED`: глобальні `robots_*`; сторінковий рівень — після E1.2 |
| 8. Спостереження через GSC у вікнах +14 / +30 / +60 днів від `done_at` | `APPROVED ARCHITECTURE` (→ D-9); **не інтегровано** |
| 9. Фіксація Observed Outcome | `APPROVED ARCHITECTURE` (→ D-6) |

Вікна +14, +30 і +60 днів — точки спостереження, а не гарантія переіндексації чи ефекту.

Порівняння «до / після»:
- однакові за тривалістю періоди з поправкою на затримку даних;
- сезонність — порівняння з минулим роком лише за наявності історії, інакше `INSUFFICIENT_DATA`;
- контрольна група подібних сторінок.

Допустимі висновки:
- «зафіксовано зміну, узгоджену з рекомендацією»;
- «змін не виявлено»;
- `INSUFFICIENT_DATA`.

Причинність без окремого доказу не стверджується.

---

## 13. International SEO та locale/domain architecture

Рішення → D-15. Поточний стан: розрив R-5 (4.3).

Цільова модель:
- кожна мовна версія — окремий домен, лише однією мовою;
- `recipe:N@locale` — мовний варіант (→ D-3);
- **централізований реєстр locale → domain** (`PROPOSED`; форма — конфігурація чи таблиця — `UNRESOLVED`) є єдиним джерелом для маршрутизації, `hreflang` і canonical;
- взаємні посилання (`hreflang` у обидва боки) — лише між підтвердженими відповідними варіантами;
- змішана мовна сторінка — помилка, яку модуль 6 виявляє, а не створює;
- одиниці вимірювання й локальні назви інгредієнтів не вигадуються (G-4): лише за перевіреними правилами або людиною.

---

## 14. Архітектурні рішення D-1…D-16 (головне джерело)

| № | Рішення | Статус |
|---|---|---|
| D-1 | Universal Sensor Registry | `APPROVED ARCHITECTURE`; backfill legacy — `UNRESOLVED / MIGRATION BLOCKER` |
| D-2 | MariaDB, без окремої графової БД | `APPROVED ARCHITECTURE` |
| D-3 | Subject Identity, три рівні | `APPROVED ARCHITECTURE`; `subject_type`/`subject_key` — `PARTIALLY IMPLEMENTED` |
| D-4 | Problem Slot | `APPROVED ARCHITECTURE`; реалізація індексу — `UNRESOLVED` |
| D-5 | Наявні канали `search`, `content_repurpose` | `UNRESOLVED` (зворотна сумісність — `APPROVED ARCHITECTURE`) |
| D-6 | Окреме зберігання Impact, Confidence, Effort, Outcome | `APPROVED ARCHITECTURE` |
| D-7 | Автентифікація й ролі | `APPROVED ARCHITECTURE` (принцип); реалізацію відкладено |
| D-8 | Ваги пріоритетів | `UNRESOLVED` |
| D-9 | Google Search Console | `APPROVED ARCHITECTURE`; не інтегровано |
| D-10 | Незмінність на рівні БД | `UNRESOLVED` |
| D-11 | Вимір продуктивності й доступності | `UNRESOLVED` |
| D-12 | Семантична подібність L2 | `APPROVED ARCHITECTURE` |
| D-13 | Джерела даних попиту | `UNRESOLVED` |
| D-14 | Дослідження конкурентів | `APPROVED ARCHITECTURE` |
| D-15 | International SEO | `APPROVED ARCHITECTURE`; список мов — `UNRESOLVED` |
| D-16 | Невалідні slug-и / 404 | `APPROVED ARCHITECTURE` (окрема задача) |

### D-1. Universal Sensor Registry — `APPROVED ARCHITECTURE`

1. Один реєстр `seo_sensor_runs` (`PROPOSED`, поля в 7.1) для всіх семи модулів. Лише додавання, без `DELETE`.
2. Нові рекомендації мають `first_sensor_run_id` і `last_seen_sensor_run_id` (`PROPOSED`, FK → `seo_sensor_runs`, `restrictOnDelete`).
3. Legacy-поля `first_audit_run_id`, `last_seen_audit_run_id`, `intel_run_id` зберігаються. У цільовій схемі вони nullable, зі збереженням FK і `restrictOnDelete`. Поточний стан: NOT NULL.
4. `sensor_channel` запуску = `source_channel` рекомендації.
5. Нормальна генерація рекомендацій — лише із запусків `completed`.
6. Модулі передають у Core лише `RecommendationCandidate`. Запис у спільну чергу виконує лише Core через `IntelWriteGuard`.
7. **Backfill.** Вигадувати відповідність старих рекомендацій новим запускам сенсорів заборонено. Єдине наявне надійне джерело — FK legacy-полів на `seo_audit_runs` / `seo_intel_runs`. Чи можна на цій основі створити для кожного прогону E1 рівно один запис `seo_sensor_runs` з явним посиланням на нього, вирішує власник. До рішення:
   - стан — `UNRESOLVED / MIGRATION BLOCKER`;
   - нові поля для legacy-рядків лишаються `NULL`;
   - legacy-рядки працюють через legacy-поля.

### D-2. Архітектура БД — `APPROVED ARCHITECTURE`

MariaDB, реляційні таблиці, реєстри й таблиці зв'язків. Окрема графова БД не потрібна. Повернутися до цього питання можна лише за вимірюваної технічної потреби: заміри запитів на реальному обсязі після E1.2.

### D-3. Subject Identity — `APPROVED ARCHITECTURE`

| Рівень | `subject_level` (`PROPOSED`) | Приклад `subject_key` |
|---|---|---|
| Global Entity | `entity` | `recipe:1234`, `category:15`, `site:global` |
| Localized Variant | `variant` | `recipe:1234@en`, `recipe:1234@uk` |
| Published Page | `page` | `url:https://…` |

- Стабільна ідентичність сутності не змішується зі змінною URL-адресою. Зв'язок між ними — лише в `seo_subject_registry` (`PROPOSED`), лише за підтвердженого відношення; невідомий зв'язок лишається невизначеним.
- **Нормалізація URL** враховує:
  - схему й домен (домен у нижньому регістрі);
  - HTTPS і порти (стандартний порт прибирається);
  - кодування (уніфікація percent-encoding без зміни значення);
  - кінцевий слеш (одне правило для всього сайту);
  - значущі query-параметри (білий список; службові прибираються);
  - canonical URL — зберігається як окремий факт, а не підміняє зібраний URL.

  **Шлях URL безумовно в нижній регістр не переводиться.** Точний алгоритм нормалізації закріплюється в C0 тестами на прикладах.
- Наявні `subject_type`/`subject_key` E2.1 (`url`, `check_code`, `sitemap`, `recipe`, `archive_recipe`, `summary`) не переписуються неконтрольовано. Відповідність їм нових рівнів задається лише явною таблицею відповідності в C0.

### D-4. Problem Slot — `APPROVED ARCHITECTURE` (реалізація індексу `UNRESOLVED`)

1. Один активний слот на комбінацію `subject_level + subject_key + problem_code` (`problem_code` — `PROPOSED`; спільний для каналів реєстр кодів закріплюється в C0).
2. `open_key = SHA-256` однозначно нормалізованого представлення цих трьох значень: фіксований порядок, роздільник, якого не може бути у значеннях, нормалізований регістр кодів.
3. Різні проблеми однієї сутності — окремі рекомендації.
4. Повторне виявлення тієї самої проблеми оновлює активну рекомендацію: подія `seen`, `last_seen_*`, нова версія доказу. Дубль не створюється. Зміна серйозності в активному слоті — подія; правило зміни пріоритету → D-8; автоматичного зниження немає (G-9).
5. `DONE` і `REJECTED` звільняють слот.
6. Унікальність активного слота гарантує БД, зокрема при конкурентних запусках.
7. Для `REJECTED` розрізняються:
   - `evidence_hash` — хеш доказу, змінюється за будь-якої зміни даних;
   - `condition_fingerprint` (`PROPOSED`) — відбиток суті стану (код, серйозність, обсяг).

   Повторне відкриття відхиленої проблеми — лише за реального погіршення `condition_fingerprint` або за визначеною cooldown-політикою. Яка з них, і з якими параметрами, — `UNRESOLVED`.
8. **Сумісність індексу не припускається.** Поточний механізм (nullable UNIQUE, кілька `NULL`) працює на контрольній точці (розд. 11). Цільову реалізацію (той самий підхід, згенерований стовпець чи інший) затверджують лише після тестів у фактичних версіях SQLite і MariaDB, включно з конкурентною вставкою на MariaDB.
9. **Відмінність від E2.1:** зараз `open_key` залежить від `rule_code` і `severity` (R-3). Перехід на слот закриває #10, MINOR-1, MINOR-2, але потребує міграції активних ключів без втрати історії. Порядок міграції — `UNRESOLVED / MIGRATION BLOCKER` до C0.

### D-5. Наявні канали — `UNRESOLVED`

- **Факт:** `search`, `social_trend`, `content_repurpose` існують лише як константа `FUTURE_CHANNELS` з коментарем «Reserved for later stages (search data, E6 social trends and content); not used in E2.1». Жоден код їх не записує.
- **Зворотна сумісність (`APPROVED ARCHITECTURE`):** значення не видаляються і не змінюють призначення без окремого рішення.
- **Невирішене:** чи `search` — це `gsc_performance`, `keyword_research` чи обидва, і чи `content_repurpose` належить модулю 7. До рішення нові канали отримують власні назви (`PROPOSED`, розд. 6), а зарезервовані значення ніхто не записує.

### D-6. Impact та Outcome — `APPROVED ARCHITECTURE`

Expected Impact, Confidence, Effort і Observed Outcome зберігаються окремо (розд. 9). Прогноз не є результатом. Початкова рекомендація і докази не переписуються наступними оцінками: оцінки — нові версії, лише додавання.

### D-7. Автентифікація й ролі — `APPROVED ARCHITECTURE` (принцип); реалізація відкладена

`--by` не є автентифікацією. До багатокористувацького процесу потрібні реальні користувачі, ролі, дозволи на кожен перехід і перевірки на сервері.

### D-8. Ваги пріоритетів — `UNRESOLVED`

Ваги не затверджуються без фактичних метрик. Можлива схема «вплив × впевненість ÷ зусилля» з урахуванням залежностей — лише робоча гіпотеза для заміру на практичному етапі.

### D-9. Google Search Console — `APPROVED ARCHITECTURE`; не інтегровано

1. Окремий Google Cloud Service Account; OAuth 2.0 service-account flow, а не персональний OAuth користувача.
2. Доступ до property — Restricted / лише читання. Scope рівно `https://www.googleapis.com/auth/webmasters.readonly`.
3. `GSC_ENABLED=false` за замовчуванням (`PROPOSED` назва змінної).
4. Секрети — поза Git, поза резервними архівами коду, поза `public/`. Перевага — автентифікація без ключа, якщо інфраструктура її підтримує. Якщо використовується JSON-ключ:
   - захищене зберігання;
   - мінімальні права на файл;
   - ротація;
   - відкликання старого ключа.
5. Search Analytics і URL Inspection — різні типи даних і різні квоти. Конкретні значення квот — `NOT VERIFIED`, звірити з документацією Google на момент реалізації.
6. Дані Search Analytics надходять із затримкою і можуть переглядатися. Кожен імпорт зберігає дату отримання і стан даних (остаточні чи попередні). Перегляд — новий запис, а не правка старого.
7. API не є повною копією даних Google: є анонімізація, агрегація, обмежена глибина історії.
8. Недоступність API або вичерпана квота дає `NOT_VERIFIED` / `INSUFFICIENT_DATA` і не ламає ядро.

### D-10. Незмінність на рівні БД — `UNRESOLVED`

Тригери для MariaDB і SQLite не досліджено. Перевірки на рівні застосунку не є повним захистом: прямий SQL поза застосунком їх оминає.

### D-11. Продуктивність і доступність — `UNRESOLVED`

Майбутній набір вимірювань: HTTP-відповідь, TTFB, Core Web Vitals, uptime. Невирішено: лабораторні (локальні) чи польові дані, джерела, вартість.

### D-12. Семантична подібність — `APPROVED ARCHITECTURE`

L2 — лише після детермінованих L0/L1. Це підказка для людини, а не автоматичний доказ і не автоматичне рішення (мітка `AI_PROPOSAL`). Конкретний механізм обирається на етапі E2.2.

### D-13. Дані попиту — `UNRESOLVED`

Джерела, крім GSC, досліджуються окремо: вартість, квоти, доступність, юридичні умови. Необмежена безкоштовність не припускається.

### D-14. Конкуренти — `APPROVED ARCHITECTURE`

Контент конкурентів не копіюється. Перед використанням кожного джерела перевіряються:
- умови використання (terms of service);
- `robots.txt`;
- ліміти частоти;
- права на використання і зберігання даних.

Зберігаються лише структурні метадані.

### D-15. International SEO — `APPROVED ARCHITECTURE`

- Окремі мовні домени.
- Жодних змішаних мов на одній сторінці.
- Централізований реєстр locale → domain.
- Взаємні посилання між відповідними мовними варіантами.
- Остаточний список мов не фіксується без окремого рішення власника (`UNRESOLVED`).

### D-16. Невалідні slug-и / 404 — `APPROVED ARCHITECTURE`

Окрема задача маршрутної діагностики, поза ядром SEO Brain. Не змішується з етапами SEO Brain.

---

## 15. Відкриті питання, ризики та залежності

| № | Питання | Причина | Ризик | Умова закриття | Залежності |
|---|---|---|---|---|---|
| U-1 | Backfill legacy-рядків у `seo_sensor_runs` (D-1) | Немає затвердженого правила відповідності | Вигадана історія або втрата зв'язку | Рішення власника щодо 1:1 з `seo_audit_runs` або відмова від backfill | C0 |
| U-2 | Реалізація унікального індексу слота (D-4) | Поведінку не перевірено в цільовій схемі | Дублі або хибні відмови | Тести на SQLite і MariaDB 10.11, включно з конкурентною вставкою | C0 |
| U-3 | Політика повторного відкриття `REJECTED` (D-4) | Не визначено «погіршення» і cooldown | Шум або приховані регресії | Визначення `condition_fingerprint` і правила в C0 з тестами | C0 |
| U-4 | Міграція активних `open_key` E2.1 у слоти (D-4) | Зміна формули ключа | Конфлікти, втрата історії | План міграції з перевіркою на копії даних | C0 |
| U-5 | NOT NULL → nullable для FK-стовпців (D-1) | Поведінку міграції не перевірено | Збій міграції, втрата FK | `up → down → up` на SQLite і тимчасовій MariaDB | C0 |
| U-6 | Обов'язковість `*_sensor_run_id` для нових рядків на рівні БД | Legacy-рядки мають `NULL` | Рядки без джерела | Рішення: лише Core/guard чи також CHECK | C0 |
| U-7 | Обмеження `sensor_channel = source_channel` на рівні БД | Не досліджено | Невідповідність каналу й запуску | Тест складеного FK / CHECK на обох рушіях | C0 |
| U-8 | Призначення `search`, `content_repurpose` (D-5) | Лише коментар у коді | Подвійні канали для одних даних | Рішення власника | C0 |
| U-9 | Ваги пріоритетів (D-8) | Немає метрик | Довільне ранжування | Метрики практичного етапу | Етап 0 |
| U-10 | Тригери незмінності (D-10) | Не досліджено | Тиха правка доказів поза застосунком | Дослідження й тести тригерів на обох рушіях | E2.2 |
| U-11 | Набір вимірів продуктивності (D-11) | Не визначено джерела | Неповні або дорогі дані | Рішення щодо лабораторних чи польових даних | Після E1.2 |
| U-12 | Джерела попиту (D-13) | Не досліджено | Витрати, порушення умов | Картка джерела (розд. 10) | E3.2 |
| U-13 | Список мов і форма реєстру locale → domain (D-15) | Рішення власника | Переробка ідентичностей | Рішення власника | До C0 (форма ключа), E4 |
| U-14 | Ролі й автентифікація (D-7) | Відкладено | Неавторизовані переходи | Рішення до багатокористувацького процесу | До продакшн-використання |
| U-15 | Механізм L2 (D-12) | Потрібен замір | Хибні збіги, ресурси | Замір на реальних даних | E2.2 |
| U-16 | Обробка конфлікту слота без провалу запуску (N4) | Поточна поведінка — провал запуску | Втрата інших кандидатів запуску | Механізм і тест конкурентного запуску | C0 / E2.2 |
| U-17 | Версія SQLite, з якою зібрано PHP | Не перевірялася для цього документа | Різниця поведінки | Фіксація версії при тестах C0 | C0 |
| U-18 | Реєстр `problem_code` і спільний слот для однієї проблеми з різних каналів (D-4) | Коди E1 — словник одного каналу | Дублі між каналами або хибне злиття різних проблем | Затверджений реєстр кодів із правилом відповідності для `seo_audit` | C0 |
| U-19 | Точний алгоритм нормалізації URL (D-3) | Визначено лише вимоги | Розщеплення однієї сторінки на кілька ключів або злиття різних | Тести на прикладах, включно з регістром шляху й кодуванням | C0 |

---

## 16. Послідовність етапів реалізації

Кожен етап — лише за окремим прямим дозволом власника. Перехід до наступного етапу — лише після проходження критеріїв приймання попереднього.

```mermaid
flowchart LR
    E0["Етап 0<br/>практичний E1+E2.1"] --> C0["C0<br/>контракти й схема"]
    C0 --> E12["E1.2<br/>технічні сенсори"]
    E12 --> E22["E2.2<br/>Content + обмеження E2.1"]
    C0 --> E31["E3.1<br/>GSC"]
    E12 -. бажано .-> E31
    E31 --> E32["E3.2<br/>Research"]
    E32 --> E33["E3.3<br/>Competitor"]
    E12 --> E4["E4<br/>International"]
    E22 --> E56["E5–E6<br/>Marketing, Social"]
    E33 --> E56
    E4 --> E56
    RD["D-16: маршрутна діагностика<br/>окрема задача"]
```

| Етап | Мета | Вхід / залежності | Реалізує | Не робить | Критерії приймання | Ризики |
|---|---|---|---|---|---|---|
| 0 | Перевірити стабільність і корисність E1 + E2.1 | `bcc11d3`; тимчасова БД за дозволом | Нічого нового; протокол прогонів | Не чіпає робочу БД `macfood` без дозволу | Немає записів поза `seo_*`; відтворюваність; оцінка частки шуму; метрики для D-8 | Нерепрезентативні дані |
| C0 | Закріпити контракти, закрити U-1…U-8, U-16…U-19 | Цей документ, підсумок етапу 0, рішення власника | `seo_sensor_runs`, `seo_subject_registry`, `RecommendationCandidate`, Problem Slot, nullable legacy-FK, розширення guard; адаптер `seo_audit` | Нових зовнішніх джерел немає; дані E2.1 не переписуються | Наявні рекомендації E2.1 працюють; тестовий канал подає кандидата без прогону E1; слот унікальний на обох рушіях, включно з конкурентною вставкою | Надмірне узагальнення; поломка E2.1 |
| E1.2 | Посилання, знімки, URL ↔ об'єкт | C0 | Таблиці знімків і посилань (`PROPOSED`), сторінкова перевірка виправлень, N5 | Немає графової СУБД; немає зовнішніх запитів | Неповнота завжди явна; сторінкове підтвердження лише за повного сумісного запуску | Обсяг, продуктивність |
| E2.2 | Контент (L2), закриття N4, #4/D-10, #9, F2–F6 | E1.2 | Обраний механізм L2; кластери; критерії повноти | Не генерує контент | Повторюваність; точність на розміченій вибірці; немає вигаданих фактів | Хибні збіги |
| E3.1 | GSC і Observed Outcome | C0, D-9; доступ до property від власника | Сенсор GSC, версійний імпорт, вікна +14/+30/+60 | Не приписує причинності; не зберігає секрети | Ідемпотентний повторний імпорт; перегляди даних — нові записи; ядро працює з вимкненим GSC | Квоти, анонімізація, історія |
| E3.2 | Попит | E3.1, D-13 | Спостереження попиту (`PROPOSED`) | Платні бази без дозволу | Джерело і період у кожного кандидата | Шум, умови джерел |
| E3.3 | Конкуренти | E3.2, D-14 | Збирач із журналом підстав доступу | Не копіює контент | Лише структурні метадані; повага до robots.txt і лімітів | Правові ризики |
| E4 | Мовні домени | C0, E1.2, D-15 | Реєстр locale → domain, перевірки `hreflang` | Не перекладає; не публікує | Кожен варіант має однозначну ідентичність і пару | Складність доменів |
| E5–E6 | Маркетинг і соцмережі | E3.x, E4 | Кандидати `marketing_plan`; вимір через outcomes | Немає окремої черги; не публікує | Кожен пункт плану посилається на докази інших модулів | Умови платформ |

Кожен етап закривається стандартним блоком перевірок:
- Pint;
- повний набір тестів на SQLite;
- 3 прогони на тимчасовій MariaDB 10.11 з контролем системної БД;
- міграції `up → down → up`;
- незалежне рецензування;
- контроль 29 захищених записів;
- без змін поза погодженим списком файлів.

---

## 17. Acceptance criteria та контрольний список перед реалізацією

### 17.1. Критерії для цієї специфікації

1. Є всі D-1…D-16 (розд. 14).
2. Кожен статус відповідає стану на контрольній точці (розд. 4).
3. Усі затверджені рішення мають статус `APPROVED ARCHITECTURE`.
4. Немає тверджень про реалізацію GSC чи інших майбутніх модулів.
5. Backfill не передбачає вигаданих ідентифікаторів запусків сенсорів (D-1 п. 7).
6. D-4 не містить неперевірених гарантій UNIQUE/NULL (D-4 п. 8, розд. 11).
7. E2.1 не описаний як автономний SEO Brain (розд. 2).
8. Схеми, таблиці й текст узгоджені; кожне рішення має одне головне джерело (розд. 14).

### 17.2. Контрольний список перед стартом будь-якого етапу

- [ ] Є окремий прямий дозвіл власника саме на цей етап.
- [ ] Закриті всі питання розд. 15, від яких залежить етап (зокрема всі `MIGRATION BLOCKER` для C0).
- [ ] Узгоджено точний список файлів і таблиць, що змінюються.
- [ ] Нові таблиці й стовпці мають рішення щодо FK, nullable, UNIQUE, режиму «лише додавання», а також тест `up → down → up`.
- [ ] Розширення `IntelWriteGuard` описано разом із тестами відмов.
- [ ] Для зовнішніх джерел є картка (розд. 10), вимикач (вимкнено за замовчуванням) і тест роботи ядра без джерела.
- [ ] Визначено, що етап **не** робить.
- [ ] Визначено критерії приймання і тести.
- [ ] Прогноз і факт розділено; немає вигаданих фактів рецептів.
