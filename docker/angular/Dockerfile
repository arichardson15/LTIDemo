FROM node:25-alpine

WORKDIR /app
RUN chown node:node /app

USER node

COPY --chown=node:node frontend/package*.json ./
RUN npm ci

COPY --chown=node:node frontend/ ./

EXPOSE 4200

CMD ["npm", "start", "--", "--host", "0.0.0.0", "--poll", "1000"]
