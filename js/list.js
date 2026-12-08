//Show the "New list name" box only when "Make a new list" is chosen.
document.querySelectorAll(".list-choice").forEach((select) => {
    const label = select.form.querySelector(".new-list");
    const input = label.querySelector("input");

    const update = () => {
        const isNew = select.value === "0";
        label.hidden = !isNew;
        input.required = isNew;
    };

    select.addEventListener("change", update);
    update();
});