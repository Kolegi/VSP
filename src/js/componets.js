function loadComponent(url, containerId) {
  const container = document.getElementById(containerId);
  if (!container) return;
  fetch(url)
    .then((response) => response.text())
    .then((data) => {
      container.innerHTML = data;
    })
    .catch((error) => console.error("Помилка завантаження компонента:", error));
}

// Завантаження хедера
loadComponent("/header.html", "header-container");

// Завантаження футера
loadComponent("/footer.html", "footer-container");

// Святковий зимовий декор (автоматично вимикається після 20 січня)
if (!document.querySelector('script[src*="winter-decor.js"]')) {
  const winterScript = document.createElement("script");
  winterScript.src = "/js/winter-decor.js";
  winterScript.defer = true;
  document.head.appendChild(winterScript);
}

// Динамічна синхронізація документів сторінок із панелі адміністратора
if (!document.querySelector('script[src*="docs-sync.js"]')) {
  const docsScript = document.createElement("script");
  docsScript.src = "/js/docs-sync.js?v=5";
  docsScript.defer = true;
  document.head.appendChild(docsScript);
}
