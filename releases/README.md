# Готовые архивы здесь не лежат — намеренно

В этом каталоге раньше публиковались собранные ZIP-архивы. Для 1.17.7 они
удалены, и вот почему.

**Архив без подписи публиковать нельзя.** Установка с настроенным
`NABILET_UPDATE_PUBLIC_KEY` отвергает манифест без подписи
(`UPDATE_SIGNATURE_MISSING`), поэтому ZIP, собранный машиной без приватного
ключа, — это ловушка: установка из него проходит, а обновление с него — нет.
Приватный ключ живёт только в секрете GitHub
`NABILET_UPDATE_PRIVATE_KEY_PEM`, и подписать архив может только CI.

**Устаревший архив под правильным номером хуже, чем никакого.** Удалённые
архивы 1.17.7 были собраны на коммите, который старше исправлений релиза
(в них нет части правок, а «update-safe» архив нёс `release.json` в корне
вместо `config/release.json`). Скачавший такой файл получает 1.17.7 по имени и
не 1.17.7 по содержимому — именно тот случай, когда номер версии перестаёт
что-либо значить.

## Как получить архивы 1.17.7

Единственный источник — job `package` из `.github/workflows/release-hosting.yml`.
Он собирает оба архива из одного коммита (тег `v1.17.7` или ручной запуск),
подписывает манифесты секретом и проверяет их до публикации:

| Архив | Назначение | Признак в содержимом |
|---|---|---|
| `nabilet-hosting-v1.17.7-<stamp>.zip` | установка | `release.json` в корне, есть `cron.php` |
| `nabilet-update-safe-v1.17.7-<stamp>.zip` | обновление существующей установки | `config/release.json`, нет `cron.php` и `README-INSTALL.txt` |

```bash
# локально (архивы будут без подписи — только для проверки сборки)
php scripts/build-hosting-zip.php --version=1.17.7 --output-dir=build
php scripts/build-hosting-zip.php --version=1.17.7 --update-safe --output-dir=build-update

# проверка того, что собрал CI (подпись обязательна)
php tools/verify-release-artifact.php \
  --manifest=release-artifacts/manifest-host.json \
  --expected-version=1.17.7 \
  --expected-commit="$GITHUB_SHA" \
  --public-key=update-public.pem \
  --check-signature
```

Лента обновлений по умолчанию — не этот каталог, а последний GitHub Release:
`https://github.com/fegerV/nabilet/releases/latest/download/manifest.json`.
