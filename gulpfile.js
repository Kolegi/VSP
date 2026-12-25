const gulp = require("gulp");
const sass = require("gulp-sass")(require("sass"));
const csso = require("gulp-csso");
const autoprefixer = require("autoprefixer");
const postcss = require("gulp-postcss");
const htmlmin = require("gulp-htmlmin");
const browserSync = require("browser-sync").create();
const { exec } = require("child_process");
const fs = require("fs");
const path = require("path");

function css() {
  return gulp
    .src("./src/scss/style.scss")
    .pipe(sass())
    .pipe(csso())
    .pipe(postcss([autoprefixer()]))
    .pipe(gulp.dest("./build"))
    .pipe(gulp.dest("./build/news"))
    .pipe(browserSync.stream());
}

function html() {
  return gulp
    .src("./src/*.html")
    .pipe(htmlmin({ collapseWhitespace: true }))
    .pipe(gulp.dest("./build"));
}

function clear(cb) {
  const buildDir = path.join(__dirname, "build");
  if (!fs.existsSync(buildDir)) {
    cb();
    return;
  }
  const keepTopLevel = new Set(["data", "image", "admin", "documents"]);
  for (const entry of fs.readdirSync(buildDir)) {
    if (keepTopLevel.has(entry)) continue;
    fs.rmSync(path.join(buildDir, entry), { recursive: true, force: true });
  }
  const docsDir = path.join(buildDir, "documents");
  if (fs.existsSync(docsDir)) {
    for (const entry of fs.readdirSync(docsDir)) {
      if (entry === "uploads") continue;
      fs.rmSync(path.join(docsDir, entry), { recursive: true, force: true });
    }
  }
  cb();
}

function tailwind(cb) {
  exec(
    "node ./node_modules/tailwindcss/lib/cli.js -i ./src/scss/_input.scss -o ./src/scss/_output.scss",
    function (err, stdout, stderr) {
      console.log(stdout);
      console.error(stderr);
      cb(err);
    }
  );
}

function adminCss(cb) {
  exec(
    "node ./node_modules/tailwindcss/lib/cli.js -c ./tailwind.admin.config.js -i ./src/admin/assets/admin.input.css -o ./build/admin/assets/admin.css --minify",
    function (err, stdout, stderr) {
      console.log(stdout);
      console.error(stderr);
      cb(err);
    }
  );
}

function copyPhpRoot() {
  return gulp.src("./src/*.php").pipe(gulp.dest("./build"));
}

function copyApi() {
  return gulp.src("./src/api/**/*", { dot: true }).pipe(gulp.dest("./build/api"));
}

function copyIncludes() {
  return gulp.src("./src/includes/**/*", { dot: true }).pipe(gulp.dest("./build/includes"));
}

function copyAdmin() {
  return gulp
    .src(
      [
        "./src/admin/**/*",
        "!./src/admin/config.php",
        "!./src/admin/assets/admin.input.css",
      ],
      { dot: true }
    )
    .pipe(gulp.dest("./build/admin"));
}

function copyfolder() {
  return gulp.src("./src/js/**/*").pipe(gulp.dest("./build/js"));
}

function copyfolderNews() {
  return gulp.src("./src/news/**/*").pipe(gulp.dest("./build/news"));
}

function copy() {
  return gulp
    .src("./src/assets/**/*", {
      encoding: false,
    })
    .pipe(gulp.dest("./build"));
}

function watching() {
  gulp.watch("./src/scss/**/*.scss", css);
  gulp.watch("./src/*.html", html).on("change", browserSync.reload);
  gulp
    .watch("./src/scss/_input.scss", tailwind)
    .on("change", browserSync.reload);
  gulp.watch("src/js/**/*.js", copyfolder).on("change", browserSync.reload);
}

function tailwindWatch() {
  exec(
    "npx tailwindcss -i ./src/scss/_input.scss -o ./src/scss/_output.scss --watch",
    function (err, stdout, stderr) {
      console.log(stdout);
      console.error(stderr);
    }
  );
}

function server() {
  browserSync.init({
    server: {
      baseDir: "./build",
    },
  });
}

function defaultTask(cb) {
  console.log("HELLO !!");
  cb();
}

exports.default = defaultTask;
exports.css = css;
exports.tailwind = tailwind;
exports.adminCss = adminCss;
exports.clear = clear;
exports.copyfolder = copyfolder;
exports.copyfolderNews = copyfolderNews;

exports.build = gulp.series(
  clear,
  tailwind,
  gulp.parallel(css, html, copy, copyfolder, copyfolderNews, copyPhpRoot, copyApi, copyIncludes, copyAdmin, adminCss)
);

exports.start = gulp.series(
  clear,
  copyfolderNews,
  tailwind,
  gulp.parallel(css, html, copyfolder, copy, copyPhpRoot, copyApi, copyIncludes, copyAdmin, adminCss),
  gulp.parallel(watching, tailwindWatch, server)
);
