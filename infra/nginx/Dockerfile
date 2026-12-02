# 1.º passo: construir o React
FROM node:22-alpine AS build
WORKDIR /frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci
COPY frontend/ ./
ARG VITE_API_URL=/api
ENV VITE_API_URL=$VITE_API_URL
# Chave pública do Reverb (alertas em tempo real). O Vite só a mete no JavaScript neste passo: mudar a chave
# obriga a reconstruir a imagem (docker compose up -d --build nginx).
ARG VITE_REVERB_APP_KEY
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY
RUN npm run build

# 2.º passo: Nginx com o site construído e a configuração do proxy
FROM nginx:1.27-alpine
COPY infra/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=build /frontend/dist /usr/share/nginx/html
