# Звіт про пілотний імпорт open-recipe-archive у MacFood

Дата: 2026-12-12. Середовище: тимчасова локальна MariaDB 10.11.14 у хмарній сесії. Це не робочий сервер сайту: вона працює на порту 3307, а її дані лежать у чернетці сесії. Статус: **імпорт виконано в проміжні таблиці `archive_*`; на сайті нічого не опубліковано.**

## 1. Підсумок

| Показник | Значення |
|---|---|
| Записів в архіві | 54 843 (31 колекція) |
| Відібрано за правами (група 1, 15 джерел) | 10 953 |
| **Імпортовано як чернетки** | **10 874** |
| Пропущено: непродовольчі (лишаються в архіві) | 68 |
| Пропущено: точні дублікати (по одному запису з групи лишається) | 11 |
| Виключено за правами (Wannée, `hollandse-keuken`) | 1 067 |
| Відкладено до перевірки прав (групи 2) | 42 823 |
| Чернетки, що потребують ручного перегляду (`needs_review`) | 912 |
| Чернетки без позначок | 9 962 |
| Опубліковано на сайті | **0** |

## 2. Джерела даних і контрольні суми

| Об'єкт | Контрольна сума |
|---|---|
| Архів `open-recipe-archive.zip` (107 719 467 байт), лише читання | SHA-256 `b172129ea0a6ffbecee2b9a6ed51e65c42414232441eb5667e321f699ef58311` — однаковий до і після імпорту |
| Походження архіву | `github.com/AdamBouhmad/open-recipe-archive`, коміт `ae3bd2c009a8899dfe63b9166fa98ae3fa8041a8` (за `.git/config` в архіві) |
| Файл рішень `database/data/archive_pilot_decisions.json` | SHA-256 `94c61aafad17c0dcf139fff30cf7947ba5732fc02e69040476e4a316aca72d4a`. Створений `tools/archive_pilot/classify.py`; повторний запуск з іншим `PYTHONHASHSEED` дає побайтно той самий файл |
| Перелік імпортованих записів (`ключ<TAB>SHA-256 рядка архіву`, відсортований) | SHA-256 `31c35ea91d468862ee42e11a6373842d55fc37b9395d04bce6ec72c3d7eed549` — **однаковий** для файлу рішень і для БД |
| `CHECKSUM TABLE archive_recipes EXTENDED` після імпорту | `1542549480` |
| `CHECKSUM TABLE archive_import_batches EXTENDED` після імпорту | `3430409854` |
| Оригінальний дамп старого MacFood `macfood-recipes.sql` (лише читання) | SHA-256 `33accecc8e83addc91427cd5415a538b8ae57bdbbbcb564b496b22d826cf8e66` |

## 3. Партія імпорту

| Поле | Значення |
|---|---|
| `archive_import_batches.id` | 1 |
| Статус | `completed` |
| Прочитано / імпортовано | 54 843 / 10 874 |
| Виключено за правами / відкладено | 1 067 / 42 823 |
| Версія відбору | `2026-12-12-final-report-group-1` |
| Початок / кінець | 2026-12-12 22:31:20 / 22:31:37 |
| Транзакція | одна (`DB::transaction`); при будь-якій помилці не лишилося б жодного запису |
| Команда | `php artisan macfood:archive-pilot-import <zip> --confirm=IMPORT-PILOT-DRAFTS` |

### Записи за книгами

| Колекція | Книга | Рік | Імпортовано |
|---|---|---|---|
| ye-old-american | The Boston Cooking-School Cook Book (F. M. Farmer) | 1896 | 1 776 |
| ye-old-american | The Whitehouse Cookbook (F. L. Gillette) | 1887 | 1 485 |
| victorian-britain | The Book of Household Management (I. Beeton) | 1861 | 1 370 |
| ye-old-american | Common Sense in the Household (M. Harland) | 1871 | 927 |
| ye-old-american | Miss Leslie's Complete Cookery (E. Leslie) | 1851 | 825 |
| australian-table | The English and Australian Cookery Book (E. Abbott) | 1864 | 713 |
| louisiana-creole | La Cuisine Creole (L. Hearn) | 1885 | 712 |
| indian-kitchen | Culinary Jottings for Madras (Wyvern) | 1885 | 501 |
| jewish-kitchen | An Easy and Economical Book of Jewish Cookery (E. Atrutel) | 1874 | 481 |
| ye-old-american | The Virginia Housewife (M. Randolph) | 1824 | 441 |
| ottoman-turkish | A Turkish Cookery Book (Turabi Efendi) | 1864 | 433 |
| indian-kitchen | The Indian Cookery Book | 1880 | 401 |
| jewish-kitchen | The Jewish Manual | 1846 | 390 |
| australian-table | The Art of Living in Australia (P. Muskett) | 1893 | 297 |
| ye-old-american | American Cookery (A. Simmons) | 1796 | 122 |
| | **Разом** | | **10 874** |

## 4. Позначки якості (збережені без змін тексту)

| Позначка | Записів | Значення |
|---|---|---|
| `depends_on_other_recipe` | 533 | Посилається на інший рецепт; текст не доповнювався |
| `incomplete` | 248 | Короткий текст, уривок або один крок; причини — у `incomplete_reasons` |
| `similar_review` | 100 (50 пар зі схожістю ≥0.9) | Для ручної перевірки; нічого не об'єднано. Пари — у `similar_to` |
| `ocr_title_suspected` | 91 | Імовірна OCR-помилка в назві (турецька книга); назва не змінена |
| `ocr_homoglyph_suspected` | 2 | Грецька/кирилична літера в латинській назві (`ottoman-turkish/aadi-baklaw`, `ottoman-turkish/chaghl-turshussu`). Назву **не виправлено**; пропозиція лише у файлі рішень (`title_suggestion`) |
| `needs_review` (хоча б одна з позначок вище) | 912 | Не публікувати без перегляду |
| `duplicate_group` | 11 записів, 11 груп | Записи, що лишилися з груп точних дублікатів. 12-та група — «Boot Polish», пропущена як непродовольча |

**Назви:** у всіх 10 874 записах `title = title_original`, тобто збігаються з архівом. Байти перевірено: для `aadi-baklaw` останній символ `D0B0` (кирилична «а») збережено.

## 5. Перевірки після імпорту

| # | Перевірка | Результат |
|---|---|---|
| 1 | `macfood:archive-pilot-verify` — порівняння поле за полем із архівом і файлом рішень | **OK**: 10 874 збігаються; 0 розбіжностей, 0 відсутніх, 0 записів не з дозволених джерел, 0 не-чернеток, 0 пропущених записів у таблиці, 0 змінених назв |
| 2 | Кількість у БД | 10 874 рядки; 10 874 унікальних (collection, source_slug); 10 874 унікальних SHA-256 рядків архіву |
| 3 | Відповідність файлу рішень | Перелік імпортованих ключів і SHA-256 ідентичний (`31c35ea9…`); 0 із 79 пропущених ключів у БД |
| 4 | Дублікати в БД | 0 однакових `body_markdown`; 0 точних дублікатів після нормалізації тексту |
| 5 | Статус | 10 874 / 10 874 — `draft` |
| 6 | Основні таблиці до і після імпорту | Без змін: `recipes` 790 (checksum 3738273339), `recipe_ingredients` 8 152 (3668369372), `categories` 14 (3064526357), `cuisines` 38 (90482504), `users` 0, `contact_messages` 0, `migrations` 11. SHA-1 вмісту 790 рецептів — `8a388564c723a63197d074826985201b8180c0bc` |
| 7 | 790 рецептів старого MacFood | `macfood:verify-legacy`: «OK: all 790 recipes match the dump exactly» |
| 8 | Старий сайт | 13 / 13 файлів побайтно збігаються зі знімком і з `main`; `main` = `origin/main` = `a78dbf1` |
| 9 | Видимість на сайті | Код сайту (контролери, маршрути, шаблони) не звертається до `archive_*`. Живий сервер: 9 сторінок — 200; sitemap — ті самі 59 адрес; адреси рецептів з архіву — 404; пошук за назвами з архіву — 0 результатів |
| 10 | Тести | `php artisan test`: 24 тести, 146 перевірок, усі пройшли (SQLite у пам'яті, штучний архів) |
| 11 | Захищені файли | Архів, `macfood-laravel12-backup.zip`, `laravel12_migrated_790.sql` — SHA-256 без змін |

## 6. Резервні копії БД і перевірка відновлення

Резервні копії лежать **у чернетці хмарної сесії**, не в репозиторії: `/tmp/claude-0/s/843990527830/scratchpad/backups/`.

| Файл | Розмір, байт | SHA-256 | Стан БД у копії |
|---|---|---|---|
| `pre_archive_tables_20261212_214444.sql` | 2 041 644 | `483ca30e1e4df3f1347dbc2d0d6b9793d05f1bd210ac799478a708b9976bcad1` | До створення таблиць `archive_*` |
| `pre_review_fields_20261212_222213.sql` | 2 050 265 | `36b642de86d5a617b44e319aeee0aa737451590b9ef725c814090fd0777dfd8a` | До додавання 6 колонок позначок |
| `pre_pilot_import_20261212_223113.sql` | 2 050 890 | `1d0d44b58c4cc9500da221893792f254a14d562cd608a3549a195906a3ea958c` | Безпосередньо перед імпортом |

Перевірки:
- **Існування й цілісність.** Усі три файли існують. SHA-256 збігається зі значеннями, записаними під час створення. Кожен закінчується рядком `-- Dump completed on …` (дамп не обірваний): копія до таблиць `archive_*` має 14 `CREATE TABLE`, дві пізніші — по 16.
- **Відновлення.** Копію `pre_pilot_import_20261212_223113.sql` відновлено в **окремий** тимчасовий екземпляр MariaDB: порожня папка даних, порт 3308; робоча БД не використовувалась. Відновлення пройшло без помилок.
  - Кількість рядків і `CHECKSUM TABLE` для `recipes`, `recipe_ingredients`, `categories`, `cuisines`, `users`, `contact_messages`, `migrations` і SHA-1 вмісту 790 рецептів **ідентичні** робочій БД безпосередньо перед імпортом.
  - `archive_recipes` — 0 рядків, як і має бути.
  - `macfood:verify-legacy` на відновленій копії: «OK: all 790 recipes match the dump exactly».
  - Тестовий екземпляр після перевірки зупинено. Його папку даних (`scratchpad/restore_test/`) не видаляли.

**Обмеження.** Жодна з копій **не містить** імпортованих 10 874 чернеток: усі зроблені до імпорту. Стан після імпорту можна відтворити повторним імпортом з архіву й файлу рішень (результат детермінований), але окремої копії цього стану немає. Також усі копії лежать у тимчасовій хмарній сесії, тож у разі її завершення вони будуть втрачені.

## 7. Відкат (лише за окремою командою)

| Рівень | Команда | Результат |
|---|---|---|
| Рядки партії | `php artisan macfood:archive-pilot-rollback --batch=1 --confirm=ROLLBACK-1` (спершу `--dry-run`) | Видаляє лише 10 874 рядки партії 1 з `archive_recipes` |
| Колонки позначок | `php artisan migrate:rollback --step=1` | Прибирає 6 колонок; SQL перевірено в режимі `--pretend` |
| Повністю | Відновлення `pre_pilot_import_20261212_223113.sql` | Стан БД безпосередньо перед імпортом (перевірено, див. розділ 6) |

## 8. Файли проєкту, пов'язані з імпортом (стан на момент звіту)

Усі файли нові, лежать у `macfood-laravel12/` і **не закомічені**.

| Файл | SHA-256 |
|---|---|
| `config/archive_pilot.php` | `6ab0b3a33cd6b5a85a1927b92c3df15d5d247aed37fd546c6e0758e40d2eb6f6` |
| `app/Models/ArchiveRecipe.php` | `4732d4a2ccfaf52b073219d8fe82f8d572b9bd71723d5828b7be91498e5c28f5` |
| `app/Models/ArchiveImportBatch.php` | `0d1ff4fa0eeee9c4799a596264aa4d08023ac47b584a09c2df427355c25c5693` |
| `app/Support/Archive/ArchiveZipReader.php` | `71ef8fc57806a3b7eca86c924146d0626c9c80aedab76309d455b49d3f6de673` |
| `app/Console/Commands/ArchivePilotImport.php` | `40eab72783e6f92a4711b199b60398ce9e325298f506003add005768886b5795` |
| `app/Console/Commands/ArchivePilotVerify.php` | `e0f6ced24f924fea9bd759fdc924a96897cb0939565582a28eaa7ee836639675` |
| `app/Console/Commands/ArchivePilotRollback.php` | `1aab113eda5ec95efea9953192a46b0096752202ac54e1d1f8049b66e3091993` |
| `database/migrations/2026_12_13_000100_create_archive_import_batches_table.php` | `ec8fd77330c85284831aed12b0ed08445ae655997653e0947ca228c6eec7b9d9` |
| `database/migrations/2026_12_13_000110_create_archive_recipes_table.php` | `545f366042d672c6fc8c8c9cdb8fc17dec004c72c67a2995a50dcb4f3bf978b3` |
| `database/migrations/2026_12_13_000120_add_review_fields_to_archive_recipes_table.php` | `c8d5e2b49c8b0ac6d4733fa19eec7ca3998b39cea73d025ddc9792c1735ecf1a` |
| `tools/archive_pilot/classify.py` | `a0730ed65a0ab3fa3e88a2ff3c86bab28ec9350cdfad2d94cb7723c389f5a5aa` |
| `database/data/archive_pilot_decisions.json` | `94c61aafad17c0dcf139fff30cf7947ba5732fc02e69040476e4a316aca72d4a` |
| `tests/Feature/ArchivePilotImportTest.php` | `89e1294b99c49085b7699f92953d263d183dea5495aa0bb9f6a2ab31d7e6a891` |

## 9. Обмеження та відкриті питання

- **Права перевірено лише за даними архіву.** Посилання на Internet Archive і Gutenberg, а також роки смерті авторів не звірено онлайн: archive.org, gutenberg.org, wikidata.org, openlibrary.org, hathitrust.org і viaf.org закриті мережевою політикою сесії. Повторну перевірку 59 джерел заплановано, щойно доступ буде відкрито.
- **Текст рецептів — редакція open-recipe-archive** (Unlicense), а не дослівний текст книг. Точність переписування зі скану не перевірялась. Відомий приклад неповного тексту — `ye-old-american/a-boiled-flour-pudding`.
- **Переклади (14 214 записів) і групи 2 (28 609)** не імпортувались і відкладені до окремого рішення.
- **Ніщо не публікувалось.** Перенесення з `archive_recipes` у `recipes` і на сайт — окремий майбутній крок, лише з дозволу власника.
- **Commit, push, merge і публікація не виконувались.**
