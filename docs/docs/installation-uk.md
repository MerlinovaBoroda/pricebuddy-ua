# Встановлення (українською)

Ця інструкція для українського форка PriceBuddy: український інтерфейс, ціни у гривні
та готові налаштування для 13 українських магазинів.

## Що потрібно

* Комп'ютер або сервер з процесором Intel чи AMD (amd64) і [Docker](https://docs.docker.com/engine/install/)
  з плагіном Compose.
* Приблизно 2 ГБ вільної оперативної пам'яті та 10 ГБ місця на диску.

## Встановлення

1. Створіть теку та завантажте файл Compose:

   ```bash
   mkdir pricebuddy && cd pricebuddy
   wget -O docker-compose.yml https://raw.githubusercontent.com/MerlinovaBoroda/pricebuddy-ua/ua/docker-compose.ua.yml
   ```

2. Створіть файл `.env` з випадковими паролями та ключем застосунку:

   ```bash
   cat > .env <<EOF
   APP_KEY=base64:$(openssl rand -base64 32)
   DB_PASSWORD=$(openssl rand -hex 16)
   DB_ROOT_PASSWORD=$(openssl rand -hex 16)
   APP_USER_EMAIL=admin@example.com
   APP_USER_PASSWORD=$(openssl rand -hex 8)
   APP_URL=http://localhost:8080
   EOF
   chmod 600 .env
   ```

3. Відкрийте `.env` і змініть `APP_USER_EMAIL` на свою адресу. Якщо відкриватимете
   PriceBuddy з інших пристроїв, вкажіть в `APP_URL` адресу сервера, наприклад
   `http://192.168.1.10:8080`.

4. Запустіть:

   ```bash
   docker compose up -d
   ```

Перший запуск триває кілька хвилин. Потім відкрийте адресу з `APP_URL` і увійдіть з
поштою та паролем з `.env`.

> **Важливо:** збережіть копію `.env`. Без `APP_KEY` PriceBuddy не зможе прочитати
> збережені ключі та паролі сервісів. Не публікуйте журнал запуску контейнера `app`:
> він містить значення з `.env`.

## Налаштування в `.env`

| Змінна | Значення |
|---|---|
| `APP_URL` | Адреса, за якою ви відкриваєте PriceBuddy |
| `APP_PORT` | Порт на сервері, типово `8080`. Якщо змінюєте його, змініть і `APP_URL` |
| `APP_TIMEZONE` | Часовий пояс, типово `Europe/Kyiv`. Вкажіть його до першого запуску |
| `APP_USER_EMAIL`, `APP_USER_PASSWORD` | Перший користувач. Діють лише під час першого запуску |

Після зміни `.env` виконайте `docker compose up -d`. Пароль користувача змінюйте в
самому застосунку.

## Перший товар

1. Відкрийте сторінку товару в магазині та скопіюйте посилання.
2. У PriceBuddy додайте новий товар і вставте посилання.
3. За бажанням вкажіть ціну, за якої потрібно надіслати сповіщення.

Типово PriceBuddy перевіряє ціни раз на день. Не робіть перевірки надто частими:
магазини можуть почати блокувати запити.

## Магазини

| Магазин | Що варто знати |
|---|---|
| Prom.ua, MOYO | Деякі видалені товари ведуть на сторінку категорії. Тоді буде помилка перевірки |
| Фокстрот, АЛЛО, Цитрус | Без особливостей |
| Епіцентр, Telemart | Якщо товару немає в наявності, ціни теж немає |
| КТС | Якщо товар продано, ціни немає. Розпізнається стан «Під замовлення» |
| АТБ | Ціна без картки АТБ, для типового магазину. Місто вибрати не можна |
| Kasta | Ціна без картки Kasta |
| MAUDAU | Багато продуктів і напоїв ведуть на сайт Сільпо. Їх відстежувати не можна |
| Stylus | Посилання з `/uk/` після домену дає назву українською |
| MAKEUP | Потребує контейнера `scraper`. Об'єм або відтінок виберіть як варіант |

Rozetka, Comfy, Brain, Intertop, ITbox, Сільпо, EVA та Yakaboo не підтримуються: вони
блокують автоматичні запити.

Якщо ви не користуєтеся MAKEUP, контейнер `scraper` можна вимкнути. Видаліть сервіс
`scraper` з `docker-compose.yml` і виконайте `docker compose up -d --remove-orphans`.

## Оновлення

Спочатку зробіть резервну копію, потім виконайте:

```bash
docker compose pull
docker compose up -d
```

База даних оновлюється автоматично. Нові магазини додайте командою:

```bash
docker compose exec app php artisan buddy:create-stores ukraine
```

З параметром `--update` команда також оновить наявні магазини. Ваші зміни в
налаштуваннях цих магазинів буде втрачено.

## Резервна копія

Створити копію бази даних:

```bash
docker compose exec -T database sh -c 'exec mysqldump --no-tablespaces -uroot -p"$MYSQL_ROOT_PASSWORD" pricebuddy' > pricebuddy.sql
```

Відновити з копії (поточні дані буде замінено):

```bash
docker compose exec -T database sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" pricebuddy' < pricebuddy.sql
```

Зберігайте разом `pricebuddy.sql` і `.env`.

## Якщо щось не працює

* Стан контейнерів: `docker compose ps`
* Під час першого запуску в журналі контейнера є помилки `Unable to set application key`
  та `Table 'pricebuddy.cache' doesn't exist`. Вони не заважають роботі.
* Журнал застосунку: `docker compose exec app tail -n 50 /app/storage/logs/laravel.log`
* Сторінка без стилів або вхід не працює: перевірте, що `APP_URL` збігається з адресою
  в браузері.
* Ціна не читається: відкрийте магазин у PriceBuddy та перевірте посилання кнопкою
  тестування.

Докладніше про всі можливості: [документація англійською](/installation).
