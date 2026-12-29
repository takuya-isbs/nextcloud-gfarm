FROM nginx:stable

COPY templates/ /usr/local/share/nginx-templates/
COPY 05-select-template.sh /docker-entrypoint.d/05-select-template.sh
COPY cert-fingerprint.sh /cert-fingerprint.sh
RUN chmod 755 /docker-entrypoint.d/05-select-template.sh
