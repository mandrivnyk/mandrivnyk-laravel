FROM serversideup/php:8.4-fpm-nginx

ARG USER_ID=1000
ARG GROUP_ID=1000

USER root

# intl — Filament; gd, exif — обробка фото; bcmath — точна арифметика грошей
RUN install-php-extensions intl gd exif bcmath

# www-data у контейнері отримує ваш UID, щоб файли лишались вашими
RUN docker-php-serversideup-set-id www-data ${USER_ID}:${GROUP_ID} \
 && docker-php-serversideup-set-file-permissions --owner ${USER_ID}:${GROUP_ID}

USER www-data
