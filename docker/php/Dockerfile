FROM php:8.5-fpm

# The app only needs core PHP; stats.php relies on the HTTP stream wrapper.
RUN echo 'allow_url_fopen=On' > /usr/local/etc/php/conf.d/zz-app.ini \
    && echo 'expose_php=Off' >> /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /opt/www
