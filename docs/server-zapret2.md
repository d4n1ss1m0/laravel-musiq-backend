# zapret2 на сервере Musiq

## Назначение и пути

На VPS `dan2002sya-vps-1` установлен zapret2 для обхода блокировки доступа к YouTube. Это отдельный серверный компонент; Laravel и GitHub Actions его не запускают.

| Объект | Путь / значение |
| --- | --- |
| Установка | `/opt/zapret2` |
| Конфигурация | `/opt/zapret2/config` |
| Список доменов текущей стратегии | `/opt/zapret2/ipset/musiq-youtube.txt` |
| Процесс | `/opt/zapret2/nfq2/nfqws2` |
| Служба | `zapret2.service` |
| Зарегистрированный unit | `/etc/systemd/system/zapret2.service` |
| Штатный unit | `/opt/zapret2/init.d/systemd/zapret2.service` |
| Скрипт запуска и остановки | `/opt/zapret2/init.d/sysv/zapret2` |

## Подтверждённое состояние на 28 ноября 2026 года

До регистрации службы `systemctl status zapret` сообщал об отсутствии unit, процессы `nfqws2` отсутствовали, а запрос к `https://www.youtube.com` завершался `SSL connection timeout`. Поиск в стандартных каталогах systemd и init не обнаружил настройки запуска zapret2.

После регистрации штатного unit подтверждены:

- `zapret2.service`: `enabled`, `active (running)`;
- успешный запуск `nfqws2` через штатный скрипт;
- применение правил nftables для IPv4 и TCP 443, очередь NFQUEUE 300;
- загрузка стратегии из текущей конфигурации, с hostlist `musiq-youtube.txt`.

Это подтверждает запуск компонента. Успешный доступ к YouTube и извлечение видео после запуска в переписке ещё не подтверждены. Причина прежнего отсутствия процесса также не установлена; связь с перезагрузкой сервера не доказана.

## Регистрация службы и автозапуск

Команды выполняются на VPS от root. Для существующей установки использован её штатный unit:

```bash
cp /opt/zapret2/init.d/systemd/zapret2.service /etc/systemd/system/zapret2.service
systemctl daemon-reload
systemctl enable --now zapret2.service
systemctl status zapret2.service --no-pager -l
```

Эта последовательность уже выполнена на сервере. При обычном обслуживании повторное копирование unit не требуется. Конфигурация `/opt/zapret2/config` при регистрации не меняется.

Проверка автозапуска и процесса:

```bash
systemctl is-enabled zapret2.service
systemctl is-active zapret2.service
pgrep -af nfqws2
```

Ожидаются `enabled`, `active` и процесс `nfqws2`. Имя службы — именно `zapret2.service`, а не `zapret.service`.

## Проверка доступа к YouTube

Сначала проверить HTTPS по IPv4:

```bash
curl -4 -I --connect-timeout 10 --max-time 20 https://www.youtube.com
```

HTTP-ответ подтверждает прохождение TLS для этого запроса. Ответ 403 или 429 означает отдельное ограничение доступа и не подтверждает возможность скачивания. Таймаут указывает на сохраняющуюся проблему соединения.

Затем проверить извлечение информации и выбор формата видео без скачивания, подставив реальную ссылку:

```bash
cd /var/www/musiq
./public/yt-dlp --simulate --no-playlist 'ССЫЛКА_НА_ВИДЕО'
```

Эта проверка не скачивает медиафайл и не подтверждает доступность всех серверов выдачи видео. Полный сценарий проверяется через обычную загрузку в приложении, в окружении его downloader/worker. Успешный запрос от root на хосте сам по себе не подтверждает работу из другого контейнера или сетевого окружения.

## Диагностика и перезапуск

```bash
systemctl status zapret2.service --no-pager -l
journalctl -u zapret2.service -n 80 --no-pager
cat /opt/zapret2/ipset/musiq-youtube.txt
```

Если служба остановлена или после изменения её конфигурации требуется перезапуск:

```bash
systemctl restart zapret2.service
systemctl status zapret2.service --no-pager -l
```

Служба использует `Restart=no`: автозагрузка после перезагрузки и автоматическое восстановление при падении — разные настройки. Включённый `enabled` обеспечивает запуск при загрузке, но не гарантирует перезапуск упавшего процесса.

При исправно работающем процессе и таймауте нужно проверить содержимое hostlist, текущую стратегию и фактические правила firewall. Не следует считать установку каталога или статус `active` достаточным подтверждением обхода блокировки.
