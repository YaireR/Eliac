//Expand each card
const page = document.querySelector("main.manage");

if (page) {
    const cards = [];

    page.querySelectorAll("section").forEach((section, index) => {
        const heading = section.querySelector("h3");
        if (!heading) {
            return;
        }

        const body = document.createElement("div");
        body.className = "card-body";
        body.id = "card-body-" + index;
        while (heading.nextSibling) {
            body.append(heading.nextSibling);
        }

        const tile = document.createElement("button");
        tile.type = "button";
        tile.className = "card-tile";
        tile.setAttribute("aria-controls", body.id);
        const label = document.createElement("span");
        label.textContent = heading.textContent;
        const arrow = document.createElement("span");
        arrow.className = "card-arrow";
        arrow.setAttribute("aria-hidden", "true");
        arrow.textContent = "▼";
        tile.append(label, arrow);

        heading.replaceWith(tile);
        section.append(body);
        section.classList.add("is-accordion");

        const setOpen = (open) => {
            body.hidden = !open;
            tile.setAttribute("aria-expanded", String(open));
            section.classList.toggle("is-open", open);
        };
        setOpen(false);
        tile.addEventListener("click", () => setOpen(body.hidden));
        cards.push({ section, body, setOpen, tile });
    });

    //Expand a card after a search (address ends in #card) or after a failed save
    const show = (card) => {
        if (card) {
            card.setOpen(true);
            card.section.scrollIntoView({ block: "start" });
        }
    };
    if (location.hash) {
        show(cards.find((c) => "#" + c.section.id === location.hash));
    }
    const failedAction = page.dataset.openAction;
    if (failedAction) {
        const card = cards.find((c) =>
            c.body.querySelector('input[name="action"][value="' + failedAction + '"]'));
        const message = page.querySelector(":scope > .bad");
        if (card && message) {
            card.body.prepend(message.cloneNode(true));
        }
        show(card);
    }
}