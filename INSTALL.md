# Быстрый запуск VARO SOUND

Проект: `podcast-media` — музыкальная веб-платформа на PHP 8+ / MySQL с SPA-интерфейсом.

## 1. Что нужно

- Windows + XAMPP с PHP 8.3+ (рекомендуется PHP 8.5), Apache и MySQL/MariaDB.
- Ключи Google reCAPTCHA настраиваются в админке: **Защита / CAPTCHA**. GD не требуется.
- Composer — не обязателен: каталог `vendor/` уже есть в репозитории.
- `yt-dlp.exe` и `ffmpeg.exe` — нужны для внешнего стриминга и конвертации.
- Свободный локальный порт 80 или настроенный VirtualHost.

## 2. Клонирование

```powershell
git clone https://github.com/MrAlexFS/PHP-Media.git
cd PHP-Media
```

Рабочая папка приложения: `podcast-media`.

## 3. Конфигурация

Скопируйте пример и заполните подключение к MySQL:

```powershell
Copy-Item podcast-media\app\config.local.example.php podcast-media\app\config.local.php
notepad podcast-media\app\config.local.php
```

По умолчанию пример рассчитан на XAMPP: пользователь `root`, пустой пароль, база
`podcast_media`. Если у вас другой пользователь MySQL — измените `db.username`,
`db.password` и `dsn`.

Токены Яндекс/Spotify/VK и прокси можно задать в этом же файле или через
переменные окружения `YANDEX_TOKEN`, `SPOTIFY_SP_DC`, `VK_TOKEN`, `PROXY_URL`.
Пустые токены не мешают запуску: внешние источники просто будут недоступны.

`APP_URL` не обязателен: адрес и схема определяются автоматически, включая
`X-Forwarded-Proto` / `X-Forwarded-SSL` за CloudPub.

После входа администратора открой **Студия → Защита / CAPTCHA** и укажи
ключи Google reCAPTCHA, режим и порог v3.

## 4. База данных

Импортируйте схему:

```powershell
# если у root есть пароль
mysql -u root -p < podcast-media\database.sql

# если пароля нет (типичный XAMPP)
mysql -u root < podcast-media\database.sql
```

Если база уже создавалась старой версией, примените:

```powershell
mysql -u root podcast_media < podcast-media\migration_optional_phone.sql
```

Телефон теперь необязателен: регистрация может проходить только по email.

Затем при необходимости создайте пользователя БД и выдайте права — это
делается вручную, потому что пароль не должен храниться в репозитории:

```sql
CREATE USER 'podcast_app'@'localhost' IDENTIFIED BY 'ваш-пароль';
GRANT ALL PRIVILEGES ON podcast_media.* TO 'podcast_app'@'localhost';
FLUSH PRIVILEGES;
```

Либо оставьте в `config.local.php` пользователя `root`.

## 5. Apache

Предпочтительный вариант — сделать `DocumentRoot` сайта равным:

```text
C:\xampp-php85\htdocs\PHP WebSite\podcast-media\public_html
```

Тогда сайт открывается по адресу `http://localhost/`.

Если DocumentRoot остаётся общим `htdocs`, открывайте:

```text
http://localhost/PHP%20WebSite/podcast-media/public_html/
```

Служебные каталоги `app`, `storage`, `vendor`, `tools` закрыты `.htaccess`
и не должны быть доступны из браузера.

## 6. Бинарники yt-dlp и ffmpeg

В репозитории бинарники не хранятся. Скачайте их в `podcast-media\bin`:

```powershell
New-Item -ItemType Directory -Force podcast-media\bin | Out-Null

Invoke-WebRequest `
  -Uri "https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp.exe" `
  -OutFile "podcast-media\bin\yt-dlp.exe"

$zip = Join-Path $env:TEMP "ffmpeg.zip"
Invoke-WebRequest `
  -Uri "https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip" `
  -OutFile $zip
Expand-Archive $zip -DestinationPath (Join-Path $env:TEMP "ffmpeg-build") -Force
$ffmpeg = Get-ChildItem (Join-Path $env:TEMP "ffmpeg-build") -Recurse -Filter "ffmpeg.exe" |
  Select-Object -First 1
Copy-Item $ffmpeg.FullName "podcast-media\bin\ffmpeg.exe" -Force
```

Проверьте:

```powershell
podcast-media\bin\yt-dlp.exe --version
podcast-media\bin\ffmpeg.exe -version
```

## 7. Права и запуск

Убедитесь, что Apache/PHP может писать в:

```text
podcast-media\storage\audio
podcast-media\storage\covers
podcast-media\storage\avatars
podcast-media\storage\cache
```

Запустите Apache и MySQL в XAMPP, откройте сайт. При первом входе
зарегистрируйте аккаунт. Чтобы выдать права администратора:

```sql
UPDATE users SET role = 'admin', is_verified = 1 WHERE username = 'ваш_логин';
```

## 8. Проверка

- `http://localhost/` — главная открывается.
- `http://localhost/search` — поиск и история.
- `http://localhost/artist/spotify/ID` — прямой маршрут (HTTP 200).
- `http://localhost/collection/tracks` — коллекция.
- `http://localhost/queue` — очередь.
- Загрузка трека и воспроизведение локального/внешнего источника.

## 9. Если сайт за CloudPub

Туннель должен передавать `Host` и `X-Forwarded-Proto: https` (или
`X-Forwarded-SSL: on`). Приложение уже учитывает эти заголовки и формирует
`<base href="https://...">`, canonical, Open Graph и manifest по HTTPS.

Если видите Mixed Content, проверьте, что туннель не перезаписывает
`X-Forwarded-Proto` на `http`, и что Apache получает внешний `Host`.

## 10. Важно о токенах

Репозиторий публичный. Если в старых коммитах оставались реальные токены
Яндекса/Spotify/VK или пароль БД — смените их в кабинетах и не добавляйте
новые в Git. Локальный `app/config.local.php` исключён из будущих коммитов.
