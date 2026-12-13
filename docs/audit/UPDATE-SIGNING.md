# Подпись релизов обновления

Документ описывает единственный поддерживаемый порядок выпуска подписанного
пакета. Он же — инструкция, если ключа ещё нет.

## Что уже есть в коде

- CI `.github/workflows/release-hosting.yml` берёт постоянный ключ из секрета
  `NABILET_UPDATE_PRIVATE_KEY_PEM` и **останавливает сборку**, если секрет не
  задан (`REQUIRE_SIGNATURE=true`). Случайный ключ на каждый релиз не создаётся.
- Публичная часть ключа попадает в пакет как `config/update-public.pem` и
  публикуется рядом с архивами; на сайте проверка идёт по
  `NABILET_UPDATE_PUBLIC_KEY`, `NABILET_UPDATE_PUBLIC_KEYS` или этому файлу.
- `ManifestVerifier` принимает пакет без подписи только при
  `NABILET_UPDATE_ALLOW_UNSIGNED=true`. Это аварийный режим, а не норма.
- `tools/verify-update-package.php --public-key=...` проверяет подпись,
  карту файлов и commit готового ZIP.

## Начальная настройка ключа (один раз)

1. Создать ключ **вне репозитория** (например, на защищённой машине):

   ```bash
   openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out update-private.pem
   openssl pkey -in update-private.pem -pubout -out update-public.pem
   ```

2. Секрет в GitHub: `Settings → Secrets and variables → Actions → New repository
   secret`, имя `NABILET_UPDATE_PRIVATE_KEY_PEM`, значение — весь текст
   `update-private.pem` вместе с `BEGIN/END`.
3. Публичный ключ закоммитить как `config/update-public.pem` (или отдать
   установкам через `NABILET_UPDATE_PUBLIC_KEY`).
4. Приватный ключ хранить только в секрете и в офлайн-копии. Потеря ключа
   означает, что новые подписанные пакеты не установятся без смены ключа на
   сайтах.

## Доверие действующих установок

Установка принимает подпись, если её подтверждает хотя бы один ключ из
`public_key`/`public_keys`. Отсюда два случая:

- **Ключ уже на сайте (в `config/update-public.pem` или в `.env`).** Ничего
  делать не нужно; новый релиз подписан тем же ключом.
- **Ключа нет (например, 1.17.8, установленная без подписи).** Подписанный
  пакет она не примет: `ManifestVerifier` вернёт `UPDATE_KEY_NOT_CONFIGURED`.
  Переход выполняется один раз вручную: администратор прописывает
  `NABILET_UPDATE_PUBLIC_KEY` (или кладёт `config/update-public.pem`) и
  устанавливает подписанный пакет. Отключать проверку подписи для этого не
  нужно и запрещено.
- **Смена ключа.** Новый ключ добавляется в `public_keys`, старый остаётся
  вторым элементом, пока все сайты не получат пакет с новым ключом. Только
  после этого старый убирается.

## Текущее состояние

Ключ создан 2026-12-13 (RSA 3072, SHA-256):

- публичная часть закоммичена как `config/update-public.pem`;
- приватная часть лежит **вне репозитория**:
  `~/nabilet-release-keys/update-private-key.pem` (права 600).

Осталось одно действие, которое может сделать только владелец репозитория:
добавить содержимое этого файла в секрет `NABILET_UPDATE_PRIVATE_KEY_PEM`.
До этого CI-сборка релиза останавливается на шаге подписи, и публикация
заблокирована. Приватный ключ нельзя коммитить, пересылать в чате или
хранить в рабочем каталоге проекта.

Порядок после настройки ключа:

1. `git tag v1.17.9 && git push origin v1.17.9`.
2. Дождаться зелёных jobs `gates`, `package`, `smoke`, `browser-e2e`, `publish`.
3. Забрать из Release оба архива и `manifest.json`.
4. Проверить на сайте: `php tools/verify-update-package.php --package=... --expected-version=1.17.9 --expected-commit=<SHA> --public-key=config/update-public.pem`.
