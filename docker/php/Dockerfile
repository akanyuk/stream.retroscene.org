FROM php:8.5-fpm

# The app only needs core PHP; stats.php relies on the HTTP stream wrapper.
RUN echo 'allow_url_fopen=On' > /usr/local/etc/php/conf.d/zz-app.ini \
    && echo 'expose_php=Off' >> /usr/local/etc/php/conf.d/zz-app.ini \
    && echo 'log_errors=On' >> /usr/local/etc/php/conf.d/zz-app.ini \
    && echo 'error_log=/proc/self/fd/2' >> /usr/local/etc/php/conf.d/zz-app.ini \
    && echo 'display_errors=Off' >> /usr/local/etc/php/conf.d/zz-app.ini \
    && echo 'clear_env = no' >> /usr/local/etc/php-fpm.d/www.conf \
    && echo 'env[VOTING_EVENTS_URL] = http://host.docker.internal' >> /usr/local/etc/php-fpm.d/www.conf

WORKDIR /opt/www
