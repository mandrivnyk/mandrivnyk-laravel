FROM serversideup/php:8.4-fpm-nginx

ARG USER_ID=1000
ARG GROUP_ID=1000

USER root

# intl — Filament; gd, exif — обробка фото; bcmath — точна арифметика грошей
RUN install-php-extensions intl gd exif bcmath

# M-14: git потрібен кнопці «оновити дані про коміти» на вкладці «Розробка».
# Каталог .git у контейнері видно, самого git не було, тож екран показував
# застарілі коміти й не давав нічого з цим зробити. Використовується лише на
# читання — `git log`, `git show`, `git rev-parse`; запис у історію з контейнера
# не робиться ніде (docs/tasks/M-14-refresh-button.md).
RUN apt-get update \
 && apt-get install -y --no-install-recommends git \
 && rm -rf /var/lib/apt/lists/*

# www-data у контейнері отримує ваш UID, щоб файли лишались вашими
RUN docker-php-serversideup-set-id www-data ${USER_ID}:${GROUP_ID} \
 && docker-php-serversideup-set-file-permissions --owner ${USER_ID}:${GROUP_ID}

USER www-data
