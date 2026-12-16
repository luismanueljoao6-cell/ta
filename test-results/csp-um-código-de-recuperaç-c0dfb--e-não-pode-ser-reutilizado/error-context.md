# Page snapshot

```yaml
- main [ref=e2]:
  - generic [ref=e4]:
    - heading "Iniciar sessão" [level=1] [ref=e5]
    - paragraph [ref=e6]: Acede à plataforma de gestão da tua empresa.
    - list [ref=e8]:
      - listitem [ref=e9]: As credenciais indicadas não são válidas.
    - generic [ref=e10]:
      - generic [ref=e11]:
        - generic [ref=e12]: E-mail
        - textbox "E-mail" [active] [ref=e13]: e2e-2fa@teste.ao
      - generic [ref=e14]:
        - generic [ref=e15]: Palavra-passe
        - generic [ref=e16]:
          - textbox "Palavra-passe" [ref=e17]
          - button "Mostrar" [ref=e18]
      - generic [ref=e19]:
        - generic [ref=e20]:
          - checkbox "Lembrar-me" [ref=e21]
          - text: Lembrar-me
        - link "Esqueceste a palavra-passe?" [ref=e22] [cursor=pointer]:
          - /url: http://127.0.0.1:8000/esqueci-palavra-passe
      - button "Entrar" [ref=e23]
    - paragraph [ref=e24]:
      - text: Ainda não tens conta?
      - link "Regista a tua empresa" [ref=e25] [cursor=pointer]:
        - /url: http://127.0.0.1:8000/registo
```