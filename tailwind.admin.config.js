/** @type {import('tailwindcss').Config} */
module.exports = {
  content: [
    "./src/admin/**/*.{php,html,js}",
  ],
  theme: {
    extend: {
      fontFamily: {
        sans: ["e-Ukraine", "Inter", "Segoe UI", "system-ui", "-apple-system", "sans-serif"],
      },
      colors: {
        brand: {
          50: "#ECFDF5",
          100: "#D1FAE5",
          200: "#A7F3D0",
          500: "#10B981",
          600: "#079F5D",
          700: "#05824C",
          800: "#04683D",
        },
        surface: {
          50: "#FAF9F7",
          100: "#F6F5F2",
          200: "#EBE9E4",
        },
        ink: {
          900: "#242424",
          700: "#363635",
          500: "#545454",
          400: "#6C6C6C",
        },
      },
    },
  },
  plugins: [],
};
