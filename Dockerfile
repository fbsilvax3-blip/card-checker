FROM php:8.2-cli

# Instala a extensão curl (necessária para o seu script chamar a API da Stripe)
RUN docker-php-ext-install curl

# Define o diretório de trabalho
WORKDIR /app

# Copia todos os seus arquivos (index.php, etc.) para o container
COPY . .

# Expõe a porta (o Render usará a porta que ele escolher, mas definimos uma padrão)
EXPOSE 8080

# Comando para iniciar o servidor PHP embutido
# Usamos ${PORT} para que o Render injete a porta correta automaticamente
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-8080}"]
