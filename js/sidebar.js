const menuBtn = document.getElementById("menuBtn");
const sidebar = document.getElementById("sidebar");
const body = document.getElementById("body");

menuBtn.addEventListener("click", () => {
    sidebar.classList.toggle("active");
});

const categoryBtn =
    document.querySelector(".dropdown-btn");

const categoryContent =
    document.querySelector(".category-content");

categoryBtn.addEventListener("click", () => {
    categoryContent.classList.toggle("active");

});

document.addEventListener("click", (event) => {

    const clickedInsideSidebar =
        sidebar.contains(event.target);

    const clickedMenuButton =
        menuBtn.contains(event.target);

    if (!clickedInsideSidebar &&
        !clickedMenuButton) {

        sidebar.classList.remove("active");
    }
});