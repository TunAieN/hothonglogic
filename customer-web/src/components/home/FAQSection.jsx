import { useState } from "react";
import { ChevronDown } from "lucide-react";
import { faqs } from "../../data/faq.js";
import Button from "../ui/Button.jsx";
import styles from "./FAQSection.module.css";
export default function FAQSection(){const[open,setOpen]=useState(0);return <section className={`section ${styles.section}`} id="faq"><div className={`container ${styles.grid}`}><div className={styles.intro}><h2 className="sectionTitle">Những điều bạn muốn biết</h2><p className="sectionDescription">Giải đáp những thắc mắc phổ biến trước khi sử dụng dịch vụ.</p><Button href="/huong-dan#faq" variant="secondary">Xem thêm câu hỏi</Button></div><div className={styles.list}>{faqs.map((item,i)=>{const expanded=i===open;return <article key={item.question}><h3><button type="button" aria-expanded={expanded} aria-controls={`answer-${i}`} onClick={()=>setOpen(expanded?-1:i)}>{item.question}<ChevronDown/></button></h3><div id={`answer-${i}`} hidden={!expanded}><p>{item.answer}</p></div></article>})}</div></div></section>}
