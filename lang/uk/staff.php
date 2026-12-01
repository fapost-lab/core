<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Персонал',
    ],

    'notifications' => [
        'escalation_subject' => 'Сповіщення від :app',
        'open'               => 'Відкрити',
    ],

    'tenant_settings' => [
        'title'      => 'Налаштування',
        'navigation' => 'Налаштування',
        'subtitle'   => 'Загальні налаштування, що поширюються на всіх асистентів тенанта.',
        'saved'      => 'Налаштування збережено',
        'tabs'       => [
            'languages'     => 'Мови',
            'runtime'       => 'Виконання',
            'broadcasts'    => 'Розсилки',
            'conversations' => 'Діалоги',
        ],
        'sections' => [
            'messaging' => 'Повідомлення',
            'flow'      => 'Сценарії',
        ],
        'fields' => [
            'content_base_language'      => 'Базова мова контенту',
            'content_base_language_help' => 'Мова, якою створюються сценарії. Не можна змінити після публікації першого сценарію.',
            'available_languages'        => 'Доступні мови',
            'available_languages_help'   => 'Мови, на які можна перекласти контент у редакторі сценаріїв.',
            'fallback_language'          => 'Резервна мова',
            'fallback_language_help'     => 'Використовується, коли в контакта та асистента не визначено мову.',
            'messaging_rate_limit'       => 'Повідомлень на хвилину (на чат)',
            'broadcast_chunk_size'       => 'Розмір частини розсилки',
            'broadcast_backpressure'     => 'Backpressure для розсилок',
            'conversation_logging'       => 'Журнал діалогів',
            'conversation_media_fetch'   => 'Завантаження вхідних медіа',
            'flow_session_ttl'           => 'TTL сесії сценарію (с)',
            'max_retry_attempts'         => 'Макс. кількість ретраїв вузла',
            'flow_fallback_message'      => 'Резервне повідомлення сценарію',
        ],
        'actions' => [
            'save' => 'Зберегти',
        ],
        'errors' => [
            'fallback_not_in_available' => 'Резервна мова має бути в списку доступних.',
            'base_lang_locked'          => 'Не можна змінити базову мову після публікації сценаріїв.',
        ],
    ],

    'permission_groups' => [
        'assistants'    => 'Асистенти',
        'users'         => 'Користувачі',
        'content'       => 'Контент',
        'contacts'      => 'Контакти',
        'conversations' => 'Діалоги',
        'analytics'     => 'Аналітика',
        'system'        => 'Система',
        'automations'   => 'Автоматизації',
    ],

    'api_tokens' => [
        'expiring' => [
            'title'  => 'API-токен «:name» незабаром спливе',
            'body'   => 'API-токен «:name» (…:last_four) спливає :date. Ротуйте його до цього й передайте новий токен інтеграціям, які його використовують.',
            'action' => 'Відкрити API-токени',
        ],
    ],

    'permissions' => [
        'labels' => [
            'manage_assistants'         => 'Керування асистентами',
            'manage_channels'           => 'Керування каналами',
            'rotate_channel_token'      => 'Ротація webhook-хешу каналу',
            'manage_assistant_settings' => 'Налаштування асистента',
            'manage_flow'               => 'Керування сценаріями (застаріле)',
            'manage_flow_definitions'   => 'Створення / редагування чернеток сценаріїв',
            'publish_flow'              => 'Публікація сценарію',
            'view_flow_sessions'        => 'Перегляд сесій та логів сценаріїв',
            'manage_flow_groups'        => 'Керування групами сценаріїв',
            'manage_translations'       => 'Редагування перекладів',
            'manage_broadcast'          => 'Керування розсилками',
            'manage_rag'                => 'Керування RAG / базою знань',
            'view_media'                => 'Перегляд медіа-бібліотеки',
            'manage_media'              => 'Керування медіа-бібліотекою',
            'manage_forms'              => 'Керування формами',
            'manage_users'              => 'Керування користувачами',
            'manage_roles'              => 'Керування ролями',
            'view_contacts'             => 'Перегляд контактів',
            'manage_contacts'           => 'Керування контактами',
            'view_conversations'        => 'Перегляд діалогів',
            'reply_conversations'       => 'Відповіді в діалогах',
            'view_analytics'            => 'Перегляд аналітики',
            'view_system'               => 'Перегляд системи',
            'manage_settings'           => 'Керування налаштуваннями',
            'view_operator_screens'     => 'Перегляд операторських екранів',
            'view_activity_log'         => 'Перегляд журналу дій',
            'manage_api_tokens'         => 'Керування API-токенами',
            'manage_automations'        => 'Керування автоматизаціями',
            'manage_credentials'        => 'Керування обліковими даними',
            'use_credentials'           => 'Використання облікових даних',
            'view_run_payloads'         => 'Перегляд даних запусків',
            'start_flow_runs'           => 'Запуск флоу через API',
            'rerun_flow'                => 'Повторний запуск прогонів',
        ],
        'descriptions' => [
            'rotate_channel_token'  => 'Перевипускає хеш webhook URL. Поточні конфігурації webhook стають недійсними до переналаштування.',
            'publish_flow'          => 'Переводить чернетку у прод. Набирає чинності негайно для всіх вхідних сесій.',
            'manage_roles'          => 'Створення та редагування користувацьких ролей та їх наборів прав.',
            'manage_flow'           => 'Застаріле право. Охоплює всі операції зі сценаріями. Використовуйте гранулярні права для нових ролей.',
            'view_conversations'    => 'Відкриває повні транскрипти листування контактів з асистентом, включно з медіа.',
            'reply_conversations'   => 'Надсилає повідомлення контакту з операторського інбоксу від імені асистента.',
            'view_operator_screens' => 'Відкриває панель черг та інші операторські екрани всієї установки: дані завдань, логи й навантаження.',
            'view_activity_log'     => 'Відкриває журнал аудиту робочого простору: хто, що й коли зробив у консолі, зокрема дії підтримки платформи всередині нього.',
            'manage_api_tokens'     => 'Відкриває екран API-токенів: випуск, ротація та відкликання токенів, з якими зовнішні системи звертаються до робочого простору. Самому токену це право не видається.',
            'manage_automations'    => 'Робить живими, змінює та прибирає під час публікації тригери за розкладом, вебхуком, API та подією, а також вмикає флоу з такими тригерами.',
            'manage_credentials'    => 'Відкриває екран облікових даних: список, створення, заміна й видалення секретів, з якими флоу звертаються до зовнішніх систем.',
            'use_credentials'       => 'Вибір збережених облікових даних у вузлі call і перевірка виклику з ними. Значення не показується.',
            'view_run_payloads'     => 'Показує повні вхідні та вихідні дані кожного вузла в трасі запуску, зокрема відповіді зовнішніх сервісів.',
            'start_flow_runs'       => 'Дозволяє токену запускати опубліковані флоу через їхній API-тригер. Видати його токену може лише адміністратор: воно дістає флоу всіх асистентів.',
            'rerun_flow'            => 'Запускає прогін автоматизації, що впав, заново, з початку і з тим самим навантаженням тригера. Усі запити до зовнішніх систем і всі повідомлення флоу надсилаються знову.',
            'manage_forms'          => 'Відкриває форми асистента: створення, зміна та видалення форм, які його сценарії надсилають, щоб зібрати кілька відповідей на одному екрані.',
        ],
        'sensitive_warning' => 'Чутливе право — перед видачею перевірте уважно.',
    ],

    'users' => [
        'label'        => 'Користувач',
        'plural_label' => 'Користувачі',

        'limit' => [
            'reached_title' => 'Досягнуто ліміт співробітників',
            'hint'          => 'Ліміт досягнуто (:current з :limit)',
        ],

        'fields' => [
            'name'     => 'Ім’я',
            'email'    => 'Email',
            'phone'    => 'Телефон',
            'role'     => 'Роль',
            'roles'    => 'Ролі',
            'password' => 'Пароль',
        ],

        'table' => [
            'name'   => 'Ім’я',
            'email'  => 'Email',
            'phone'  => 'Телефон',
            'status' => 'Статус',
            'active' => 'Активний',
            'roles'  => 'Ролі',
        ],

        'status' => [
            'pending'   => 'Очікує активації',
            'active'    => 'Активний',
            'suspended' => 'Заблокований',
        ],

        'platform_support' => 'Підтримка платформи',

        'actions' => [
            'resend_activation' => 'Надіслати активацію знову',
            'deactivate'        => 'Деактивувати',
            'activate'          => 'Активувати',
        ],
    ],

    'support_access' => [
        'banner'         => 'Ви увійшли як підтримка платформи (:name, :email).',
        'leave'          => 'Вийти',
        'invalid_link'   => 'Посилання входу підтримки недійсне або термін його дії минув.',
        'reserved_email' => 'Адреси в домені .invalid зарезервовано.',
        'protected'      => 'Обліковий запис підтримки платформи не можна змінювати.',
    ],

    'assistants' => [
        'label'        => 'Асистент',
        'plural_label' => 'Асистенти',

        'limit' => [
            'reached_title' => 'Досягнуто ліміт асистентів',
            'hint'          => 'Ліміт досягнуто (:current з :limit)',
        ],

        'fields' => [
            'name'                => 'Назва',
            'default_language'    => 'Мова за замовчуванням',
            'available_languages' => 'Доступні мови',
            'is_active'           => 'Активний',
            'fallback_message'    => 'Повідомлення за замовчуванням',
            'default_flow'        => 'Сценарій за замовчуванням',
            'default_flow_help'   => 'Буде доступно після ввімкнення домену Flow.',
            'settings'            => 'Налаштування',
            'settings_key'        => 'Ключ',
            'settings_value'      => 'Значення',
            'settings_add'        => 'Додати',
        ],

        'table' => [
            'updated_at' => 'Оновлено',
        ],

        'actions' => [
            'manage' => 'Керувати',
        ],
    ],

    'channels' => [
        'label'        => 'Канал',
        'plural_label' => 'Канали',

        'limit' => [
            'reached_title' => 'Досягнуто ліміт каналів',
            'hint'          => 'Ліміт досягнуто (:current з :limit)',
        ],

        'fields' => [
            'type'                 => 'Канал',
            'token'                => 'Токен',
            'secret_token'         => 'Секретний токен',
            'secret_token_help'    => 'Для перевірки заголовка Telegram X-Telegram-Bot-Api-Secret-Token.',
            'is_active'            => 'Активний',
            'webhook_hash'         => 'Webhook hash',
            'webhook_hash_help'    => 'Публічна частина webhook URL, зареєстрованого у провайдера. Змінюється дією «Ротувати webhook hash».',
            'bot_link'             => 'Бот',
            'bot_link_pending'     => 'Очікує реєстрації',
            'allowed_updates'      => 'Allowed updates',
            'allowed_updates_help' => 'Типи Telegram-апдейтів, які має отримувати цей webhook.',
            'max_connections'      => 'Max connections',
            'max_connections_help' => 'Паралелізм доставки Telegram webhook, від 1 до 100. Типово 40.',
            'config'               => 'Налаштування каналу',
            'config_key'           => 'Ключ',
            'config_value'         => 'Значення',
            'config_add'           => 'Додати',
            'webhook_status'       => 'Вебхук',
            'webhook_failed'       => 'Не зареєстровано',
            'updated_at'           => 'Оновлено',
        ],

        'types' => [
            'telegram' => 'Telegram',
        ],

        'actions' => [
            'rotate_webhook_hash'             => 'Ротувати webhook hash',
            'rotate_webhook_hash_description' => 'Публічний URL webhook зміниться. Оновіть налаштування webhook у каналі після ротації.',
            'reregister_webhook'              => 'Зареєструвати вебхук знову',
            'generate_secret_token'           => 'Згенерувати',
            'select_all'                      => 'Вибрати всі',
            'clear_all'                       => 'Очистити',
        ],

        'notifications' => [
            'hash_rotated_title'              => 'Webhook hash оновлено',
            'webhook_failed_title'            => 'Вебхук не зареєстровано',
            'webhook_failed_body'             => 'Канал збережено, але провайдер не прийняв вебхук, тому повідомлення поки не надходять. Перевірте токен і оберіть «Зареєструвати вебхук знову».',
            'webhook_deregister_failed_title' => 'Зняття вебхука не підтверджено',
            'webhook_deregister_failed_body'  => 'Зміну збережено, але провайдер не підтвердив зняття старого вебхука. Це безпечно: на нього більше нічого не маршрутизується.',
            'webhook_registered_title'        => 'Вебхук зареєстровано',
        ],
    ],

    'tenant_translations' => [
        'label'        => 'Переклад',
        'plural_label' => 'Переклади',
        'navigation'   => 'Переклади',
        'subtitle'     => 'Системні повідомлення та підписи, які бот надсилає користувачам. Системні значення вже заповнені — введіть своє, щоб перевизначити для конкретної мови.',
        'saved'        => 'Переклади збережено',
        'reset_done'   => 'Перевизначення для ключа видалено',

        'fields' => [
            'key'                 => 'Ключ',
            'group'               => 'Група',
            'description'         => 'Опис',
            'locale_default_hint' => 'Системне значення: «:default»',
        ],

        'actions' => [
            'edit'  => 'Редагувати',
            'save'  => 'Зберегти',
            'reset' => 'Скинути до системних',
        ],
    ],

    'roles' => [
        'label'        => 'Роль',
        'plural_label' => 'Ролі',

        'system' => [
            'admin'           => 'Адміністратор',
            'content_manager' => 'Контент-менеджер',
            'analyst'         => 'Аналітик',
        ],

        'fields' => [
            'name'         => 'Системна назва',
            'display_name' => 'Відображувана назва',
        ],

        'table' => [
            'name'         => 'Назва',
            'display_name' => 'Відображувана назва',
            'system'       => 'Системна',
            'permissions'  => 'Права',
        ],
    ],

    'dashboard' => [
        'chart' => [
            'flow_activity' => [
                'heading'  => 'Активність сценаріїв (останні 14 днів)',
                'executed' => 'Виконано',
                'failed'   => 'Помилки',
            ],
        ],
        'stats' => [
            'assistants' => [
                'label'       => 'Асистенти',
                'description' => ':count активні',
            ],
            'contacts' => [
                'label'       => 'Контакти',
                'description' => 'Всього зареєстровано',
            ],
            'channels' => [
                'label'       => 'Канали',
                'description' => 'Всього :total, підключено :active',
            ],
            'published_flows' => [
                'label'       => 'Опубліковані сценарії',
                'description' => 'Розгорнуто в продакшн',
            ],
            'waiting_sessions' => [
                'label'       => 'Сесії в очікуванні',
                'description' => 'На паузі або чекають введення',
            ],
            'staff_users' => [
                'label'       => 'Співробітники',
                'description' => 'З доступом до цього тенанта',
            ],
        ],
    ],

    'workspace_deletion' => [
        'greeting'  => 'Вітаємо, :name',
        'scheduled' => [
            'subject'       => 'Заплановано видалення робочого простору :workspace',
            'body'          => 'Видалення робочого простору «:workspace» запросив(ла) :requested_by, :requested_at.',
            'starts'        => 'Видалення почнеться :starts_at.',
            'irreversible'  => 'Усе в просторі буде видалено безповоротно: діалоги, контакти, боти й канали, медіафайли, користувачі та налаштування. Нічого не зберігається, відновити нічого не можна.',
            'cancel_hint'   => 'До цього моменту простір працює як зазвичай, а будь-який адміністратор може скасувати видалення в налаштуваннях простору.',
            'cancel_button' => 'Відкрити налаштування й скасувати',
        ],
        'cancelled' => [
            'subject'      => 'Видалення робочого простору :workspace скасовано',
            'body'         => 'Видалення робочого простору «:workspace» скасував(ла) :cancelled_by.',
            'requested'    => 'Його запросив(ла) :requested_by, :requested_at.',
            'nothing_lost' => 'Нічого не видалено, простір працює як і раніше.',
        ],
    ],
];
