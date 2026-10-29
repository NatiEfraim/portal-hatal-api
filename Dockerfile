# Use the official PHP image with Apache
FROM php:8.4-apache

# Set working directory to Laravel root
WORKDIR /var/www/html

# Install system dependencies
RUN apt-get update && \
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libwebp-dev \
    libx11-xcb1 \
    libxcomposite1 \
    libasound2 \
    libatk1.0-0 \
    libatk-bridge2.0-0 \
    libcairo2 \
    libcups2 \
    libdbus-1-3 \
    libexpat1 \
    libfontconfig1 \
    libgbm1 \
    libgcc1 \
    libglib2.0-0 \
    libgtk-3-0 \
    libnspr4 \
    libnss3 \
    libpango-1.0-0 \
    libpangocairo-1.0-0 \
    libstdc++6 \
    libx11-6 \
    libxcb1 \
    libxcursor1 \
    libxdamage1 \
    libxext6 \
    libxfixes3 \
    libxi6 \
    libxrandr2 \
    libxrender1 \
    libxss1 \
    libxtst6 \
    default-mysql-client \
    zip \
    unzip \
    libzip-dev \
    libssl-dev \
    git \
    vim \
    iputils-ping \
    curl \
    sudo \
    net-tools && \
    rm -rf /var/lib/apt/lists/*

# Explicitly set PHP memory limit and upload sizes
RUN sed -i 's/memory_limit = .*/memory_limit = 256M/' /usr/local/etc/php/php.ini-development && \
    sed -i 's/memory_limit = .*/memory_limit = 256M/' /usr/local/etc/php/php.ini-production && \
    sed -i 's/upload_max_filesize = .*/upload_max_filesize = 128M/' /usr/local/etc/php/php.ini-development && \
    sed -i 's/upload_max_filesize = .*/upload_max_filesize = 128M/' /usr/local/etc/php/php.ini-production && \
    sed -i 's/post_max_size = .*/post_max_size = 128M/' /usr/local/etc/php/php.ini-development && \
    sed -i 's/post_max_size = .*/post_max_size = 128M/' /usr/local/etc/php/php.ini-production && \
    cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini

# Configure GD with additional support
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp

# Configure FTP with TLS support (FTPS, FTP_SSL=true)
RUN docker-php-ext-configure ftp --with-ftp-ssl

# Install PHP extensions (ftp: required by league/flysystem-ftp, the FTP import)
RUN docker-php-ext-install pdo pdo_mysql gd zip ftp

# Install Composer globally
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Modify the default Apache port from 80 to 8080
RUN sed -i 's/80/8080/g' /etc/apache2/sites-available/000-default.conf /etc/apache2/ports.conf

# Modify the default Apache configuration to point to Laravel's public directory
RUN sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf

# Enable mod_rewrite for Apache
RUN a2enmod rewrite

# Install Node.js and npm
RUN curl -fsSL https://deb.nodesource.com/setup_current.x | bash - && \
    apt-get install -y --no-install-recommends nodejs && \
    rm -rf /var/lib/apt/lists/*

# Copy the existing Laravel project into the container
COPY . /var/www/html/

# Remove cached config from the build machine
RUN rm -f /var/www/html/bootstrap/cache/*.php

# Replace current project files with ADFS files
RUN mv /var/www/html/ADFS/session.php /var/www/html/config && \
    mv /var/www/html/ADFS/AuthController.php /var/www/html/app/Http/Controllers

# Delete ADFS directory
RUN rm -rf /var/www/html/ADFS

# Workaround to allow composer install as a superUser
ENV COMPOSER_ALLOW_SUPERUSER=1

# Run Composer install for Laravel project dependencies
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Add the storage:link command
RUN php artisan storage:link

# Grant permissions for the storage and bootstrap/cache directories
RUN mkdir -p /var/www/html/storage/logs /var/www/html/bootstrap/cache && \
    chown -R www-data:www-data /var/www/html && \
    chmod -R 755 /var/www/html && \
    chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Fix Passport key permissions
RUN if [ -f /var/www/html/storage/oauth-private.key ]; then chmod 600 /var/www/html/storage/oauth-private.key; fi && \
    if [ -f /var/www/html/storage/oauth-public.key ]; then chmod 600 /var/www/html/storage/oauth-public.key; fi

# Create a script to run Apache and the Laravel Scheduler
RUN echo '#!/bin/bash\n\
    # Clear old caches and run the migrations that did not run yet (a failure does not stop the container)\n\
    php /var/www/html/artisan optimize:clear --no-interaction\n\
    php /var/www/html/artisan migrate --force --no-interaction || echo "migrate failed, see the log above"\n\
    # Start Apache in the foreground\n\
    apache2-foreground &\n\
    # Start the queue worker (runs the queued jobs, such as the tasks import)\n\
    (\n\
    while [ true ]; do\n\
    php /var/www/html/artisan queue:work --verbose --sleep=3 --tries=3 --timeout=90 --max-time=3600 --no-interaction\n\
    sleep 5\n\
    done\n\
    ) &\n\
    # Start the scheduler in a separate process\n\
    (\n\
    while [ true ]; do\n\
    php /var/www/html/artisan schedule:run --verbose --no-interaction &\n\
    sleep 60\n\
    done\n\
    ) &\n\
    # Monitor the scheduler process\n\
    SCHEDULER_PID=$!\n\
    while [ -e /proc/$SCHEDULER_PID ]; do\n\
    sleep 5\n\
    done\n' > /usr/local/bin/start-scheduler

# Make the script executable
RUN chmod +x /usr/local/bin/start-scheduler

# Add a health check instruction
HEALTHCHECK --interval=5m --timeout=3s \
    CMD curl -f http://localhost:8080/ || exit 1

# Expose port 8080
EXPOSE 8080

# Add www-data to sudoers
RUN echo 'www-data ALL=(ALL) NOPASSWD:ALL' >> /etc/sudoers

# Set password for www-data
RUN echo 'www-data:admin' | chpasswd

# Switch to user www-data for subsequent commands and container runtime
USER www-data

# Start script or Apache in the foreground based on the container role
CMD ["/usr/local/bin/start-scheduler"]
