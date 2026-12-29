FROM mcr.microsoft.com/playwright:v1.66.0-noble

RUN apt-get update \
    && apt-get install -y --no-install-recommends fonts-noto-cjk \
    && rm -rf /var/lib/apt/lists/*

COPY fonts.conf /etc/fonts/conf.d/50-japanese.conf

# This CLI is built on a newer Playwright than the image. When bumping either, check
# that the browser revisions in playwright-core/browsers.json match /ms-playwright.
RUN npm install --global @playwright/cli@0.1.27 \
    && playwright-cli --version
