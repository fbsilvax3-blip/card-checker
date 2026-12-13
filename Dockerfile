# Usa a imagem oficial do PHP com CLI
FROM php:8.2-cli

# Instala dependências do sistema:
# - libcurl-dev: bibliotecas de desenvolvimento para o cURL
# - gcc: compilador C (necessário para compilar a extensão)
# - make: ferramenta de build
RUN apt-get update && apt-get install -y \
    libcurl4-openssl-dev \
    gcc \
    make \
    && docker-php-ext-install curl \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Define o diretório de trabalho
WORKDIR /app

# Copia todos os seus arquivos (index.php, etc.) para o container
COPY . .

# Expõe a porta (o Render usará a porta que ele escolher, mas definimos uma padrão)
EXPOSE 8080

# Comando para iniciar o servidor PHP embutido
# Usamos ${PORT} para que o Render injete a porta correta automaticamente
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-8080}"]
