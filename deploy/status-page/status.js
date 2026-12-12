/*
 * The public status page (enterprise gaps A8; docs/ops/status-page.md).
 *
 * Reads /live.json (the API's GET /system/status, through Caddy) every
 * minute. When that fails, reads /snapshot.json, the copy the API last
 * saved, and says the information may be out of date. Text is built with
 * textContent only: nothing from the server is ever treated as HTML.
 */
(function () {
  "use strict";

  var TEXT = {
    fr: {
      loading: "Chargement…",
      overall: {
        operational: "Tous les services fonctionnent normalement",
        degraded: "Certains services sont plus lents que d’habitude",
        partial_outage: "Certains services sont partiellement indisponibles",
        major_outage: "Un service est indisponible",
        maintenance: "Maintenance en cours",
        unknown: "Impossible de joindre nos services pour le moment"
      },
      state: {
        operational: "Fonctionne normalement",
        degraded: "Plus lent que d’habitude",
        partial_outage: "Partiellement indisponible",
        major_outage: "Indisponible",
        maintenance: "Maintenance",
        unknown: "Inconnu"
      },
      status: { investigating: "En cours d’analyse", identified: "Cause identifiée", monitoring: "Corrigé, sous surveillance", resolved: "Résolu" },
      components: "Services",
      incidents: "Incidents",
      noIncidents: "Aucun incident ces 14 derniers jours.",
      updated: "Mis à jour : ",
      stale: "Nos serveurs ne répondent pas en ce moment. Voici les dernières informations enregistrées ; elles peuvent être dépassées.",
      unreachable: "Nos serveurs ne répondent pas en ce moment. Nous y travaillons.",
      title: "TastyLife – État des services"
    },
    en: {
      loading: "Loading…",
      overall: {
        operational: "All services are working normally",
        degraded: "Some services are slower than usual",
        partial_outage: "Some services are partly down",
        major_outage: "A service is down",
        maintenance: "Maintenance in progress",
        unknown: "We cannot reach our services right now"
      },
      state: {
        operational: "Working normally",
        degraded: "Slower than usual",
        partial_outage: "Partly down",
        major_outage: "Down",
        maintenance: "Maintenance",
        unknown: "Unknown"
      },
      status: { investigating: "Investigating", identified: "Cause found", monitoring: "Fixed, watching", resolved: "Resolved" },
      components: "Services",
      incidents: "Incidents",
      noIncidents: "No incident in the last 14 days.",
      updated: "Updated: ",
      stale: "Our servers are not answering right now. This is the last information saved; it may be out of date.",
      unreachable: "Our servers are not answering right now. We are working on it.",
      title: "TastyLife – Service status"
    }
  };

  var STATES = ["operational", "degraded", "partial_outage", "major_outage", "maintenance"];
  var lang = pickLanguage();
  var last = null;
  var lastSource = null;

  function pickLanguage() {
    try {
      var saved = window.localStorage.getItem("tastylife-status-lang");
      if (saved === "fr" || saved === "en") return saved;
    } catch (e) { /* storage may be off */ }
    var wanted = (navigator.languages || [navigator.language || "fr"]);
    for (var i = 0; i < wanted.length; i++) {
      var tag = String(wanted[i]).toLowerCase();
      if (tag.indexOf("fr") === 0) return "fr";
      if (tag.indexOf("en") === 0) return "en";
    }
    return "fr";
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function known(state) {
    return STATES.indexOf(state) >= 0 ? state : "unknown";
  }

  function when(iso) {
    if (!iso) return "";
    var date = new Date(iso);
    if (isNaN(date.getTime())) return "";
    return date.toLocaleString(lang === "fr" ? "fr-FR" : "en-GB", { dateStyle: "medium", timeStyle: "short", timeZone: "Africa/Kinshasa" });
  }

  function pick(pair) {
    if (!pair) return "";
    return pair[lang] || pair.fr || pair.en || "";
  }

  function render() {
    var t = TEXT[lang];
    document.documentElement.lang = lang;
    document.title = t.title;
    document.getElementById("components-title").textContent = t.components;
    document.getElementById("incidents-title").textContent = t.incidents;
    var buttons = document.querySelectorAll("[data-lang]");
    for (var b = 0; b < buttons.length; b++) {
      buttons[b].setAttribute("aria-pressed", buttons[b].getAttribute("data-lang") === lang ? "true" : "false");
    }

    var overall = document.getElementById("overall");
    var overallText = document.getElementById("overall-text");
    var updated = document.getElementById("updated");
    var list = document.getElementById("components");
    var incidents = document.getElementById("incidents");
    list.textContent = "";
    incidents.textContent = "";

    if (last === null) {
      overall.className = "overall overall-unknown";
      overallText.textContent = lastSource === "none" ? t.overall.unknown : t.loading;
      updated.textContent = lastSource === "none" ? t.unreachable : "";
      return;
    }

    var state = lastSource === "live" ? known(last.overall) : "unknown";
    overall.className = "overall overall-" + state;
    overallText.textContent = lastSource === "live" ? t.overall[state] : t.overall.unknown;
    updated.textContent = t.updated + when(last.updated_at);

    if (lastSource === "snapshot") {
      incidents.appendChild(el("p", "banner", t.stale));
    }

    (last.components || []).forEach(function (c) {
      var s = known(c.state);
      var item = el("li");
      item.appendChild(el("span", null, pick(c.name)));
      var right = el("span", "state state-" + s, t.state[s]);
      if (c.note) right.appendChild(el("span", "note", c.note));
      item.appendChild(right);
      list.appendChild(item);
    });

    var shown = last.incidents || [];
    if (shown.length === 0) {
      incidents.appendChild(el("p", "muted", t.noIncidents));
    }
    shown.forEach(function (incident) {
      var box = el("article", "incident");
      box.appendChild(el("h3", null, pick(incident.title)));
      box.appendChild(el("p", "muted", (t.status[incident.status] || incident.status) + " · " + when(incident.started_at)));
      var updates = el("ol");
      (incident.updates || []).forEach(function (u) {
        var line = el("li");
        line.appendChild(el("strong", null, (t.status[u.status] || u.status) + " – " + when(u.at) + ": "));
        line.appendChild(document.createTextNode(pick(u.body)));
        updates.appendChild(line);
      });
      box.appendChild(updates);
      incidents.appendChild(box);
    });
  }

  function load(url) {
    return fetch(url, { cache: "no-store", headers: { Accept: "application/json" } }).then(function (response) {
      if (!response.ok) throw new Error(String(response.status));
      return response.json();
    });
  }

  function refresh() {
    load("/live.json")
      .then(function (body) {
        last = body && body.data ? body.data : null;
        lastSource = last ? "live" : "none";
      })
      .catch(function () {
        return load("/snapshot.json")
          .then(function (body) {
            last = body && body.components ? body : null;
            lastSource = last ? "snapshot" : "none";
          })
          .catch(function () {
            last = null;
            lastSource = "none";
          });
      })
      .then(render);
  }

  document.addEventListener("DOMContentLoaded", function () {
    var buttons = document.querySelectorAll("[data-lang]");
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].addEventListener("click", function (event) {
        lang = event.currentTarget.getAttribute("data-lang") === "en" ? "en" : "fr";
        try { window.localStorage.setItem("tastylife-status-lang", lang); } catch (e) { /* ignore */ }
        render();
      });
    }
    render();
    refresh();
    window.setInterval(refresh, 60000);
  });
})();
